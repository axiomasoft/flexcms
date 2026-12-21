<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\Data\RootProposal;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerifiedTrustRoots;

final readonly class RotateTrust
{
    private const array CANDIDATE_FIELDS = [
        'format',
        'version',
        'previous',
        'kid',
        'publicKeyB64',
        'trustSetDigest',
        'validFrom',
        'validUntil',
    ];

    public function verify(
        TrustRoots $current,
        RootProposal $proposal,
        DateTimeImmutable $now,
    ): VerifiedTrustRoots {
        $rawPayload = CanonicalJson::decodeBase64Strict($proposal->payloadB64, 'payloadB64');
        $parsedCandidate = CanonicalJson::decodeStrictWithShape($rawPayload);
        $candidate = $parsedCandidate['value'];
        if (! CanonicalJson::isJsonObject($candidate, $parsedCandidate['types'], '')) {
            throw new TrustException('invalid_root_proposal', 'rotate_trust', 'Trust root candidate must be a JSON object.', 400);
        }

        foreach (array_keys($candidate) as $field) {
            if (! in_array($field, self::CANDIDATE_FIELDS, true)) {
                throw new TrustException('unknown_field', 'rotate_trust', "Unexpected trust root field: {$field}.", 400);
            }
        }
        foreach (self::CANDIDATE_FIELDS as $field) {
            if (! array_key_exists($field, $candidate)) {
                throw new TrustException('missing_field', 'rotate_trust', "Missing trust root field: {$field}.", 400);
            }
        }
        if ($candidate['format'] !== 'trust-root.v1') {
            throw new TrustException('format_mismatch', 'rotate_trust', 'Trust root proposal must use format trust-root.v1.', 400);
        }
        if (! is_int($candidate['version']) || ! is_int($candidate['previous'])) {
            throw new TrustException('invalid_trust_version', 'rotate_trust', 'Trust root version and previous must be integers.', 400);
        }
        if (! is_string($candidate['kid']) || $candidate['kid'] === ''
            || ! is_string($candidate['publicKeyB64']) || $candidate['publicKeyB64'] === ''
            || ! is_string($candidate['trustSetDigest']) || ! CanonicalJson::isLowerHex($candidate['trustSetDigest'], 64)
            || ! is_string($candidate['validFrom']) || ! is_string($candidate['validUntil'])) {
            throw new TrustException('invalid_root_proposal', 'rotate_trust', 'Invalid trust root candidate field values.', 400);
        }

        // Canonical payload check: payload bytes must equal C(candidate)
        if ($rawPayload !== CanonicalJson::encode($candidate)) {
            throw new TrustException('non_canonical_root_payload', 'rotate_trust', 'Trust root payload bytes are not canonical JSON.', 400);
        }

        // Version monotonicity: reject replayed versions and version gaps
        if ($candidate['version'] <= $current->version) {
            throw new TrustException(
                'reject_replayed_version',
                'rotate_trust',
                "Trust root version {$candidate['version']} cannot replay or regress from version {$current->version}.",
                409,
                ['currentVersion' => $current->version, 'candidateVersion' => $candidate['version']],
            );
        }
        if ($candidate['previous'] !== $current->version || $candidate['version'] !== $current->version + 1) {
            throw new TrustException(
                'trust_version_gap',
                'rotate_trust',
                "Trust root candidate version {$candidate['version']} (previous {$candidate['previous']}) is not exact successor of {$current->version}.",
                409,
                ['currentVersion' => $current->version, 'candidateVersion' => $candidate['version']],
            );
        }

        $nextRawPublicKey = CanonicalJson::decodeBase64Strict($candidate['publicKeyB64'], 'publicKeyB64');
        if (strlen($nextRawPublicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new TrustException('invalid_public_key_length', 'rotate_trust', 'Next root Ed25519 public key must be 32 bytes.', 400);
        }

        // Index signatures by kid (reject duplicates or malformed entries)
        $sigMap = [];
        foreach ($proposal->signatures as $sig) {
            if (! is_array($sig) || ! isset($sig['kid'], $sig['signatureB64'])
                || ! is_string($sig['kid']) || ! is_string($sig['signatureB64'])) {
                throw new TrustException('invalid_signature_entry', 'rotate_trust', 'Malformed signature entry in root proposal.', 400);
            }
            if (isset($sigMap[$sig['kid']])) {
                throw new TrustException('duplicate_signature_kid', 'rotate_trust', "Duplicate signature for kid '{$sig['kid']}'.", 400);
            }
            $sigMap[$sig['kid']] = $sig['signatureB64'];
        }

        if (! isset($sigMap[$current->rootKid])) {
            throw new TrustException(
                'reject_missing_previous_signature',
                'rotate_trust',
                "Missing required signature from previous trusted root '{$current->rootKid}'.",
                403,
                ['expectedKid' => $current->rootKid],
            );
        }
        if (! isset($sigMap[$candidate['kid']])) {
            throw new TrustException(
                'reject_missing_next_signature',
                'rotate_trust',
                "Missing required signature from candidate root '{$candidate['kid']}'.",
                403,
                ['expectedKid' => $candidate['kid']],
            );
        }

        $message = "flexcms/trust-root.v1\x00".$rawPayload;

        $prevSigBytes = CanonicalJson::decodeBase64Strict($sigMap[$current->rootKid], 'signatureB64');
        if (strlen($prevSigBytes) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($prevSigBytes, $message, $current->rawRootPublicKey())) {
            throw new TrustException(
                'invalid_previous_signature',
                'rotate_trust',
                'Previous trusted root signature verification failed.',
                403,
                ['kid' => $current->rootKid],
            );
        }

        $nextSigBytes = CanonicalJson::decodeBase64Strict($sigMap[$candidate['kid']], 'signatureB64');
        if (strlen($nextSigBytes) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($nextSigBytes, $message, $nextRawPublicKey)) {
            throw new TrustException(
                'invalid_next_signature',
                'rotate_trust',
                'Candidate root signature verification failed.',
                403,
                ['kid' => $candidate['kid']],
            );
        }

        $actualTrustSetDigest = CanonicalJson::sha256($proposal->trustSetRawBytes);
        if (! hash_equals($candidate['trustSetDigest'], $actualTrustSetDigest)) {
            throw new TrustException(
                'reject_changed_trust_set',
                'rotate_trust',
                'Trust set digest does not match signed trustSetDigest.',
                403,
            );
        }

        $validFrom = CanonicalJson::parseRfc3339Utc($candidate['validFrom'], 'validFrom');
        $validUntil = CanonicalJson::parseRfc3339Utc($candidate['validUntil'], 'validUntil');
        if ($now < $validFrom) {
            throw new TrustException('trust_root_not_yet_valid', 'rotate_trust', 'Trust root candidate is not yet valid.', 403);
        }
        if ($now >= $validUntil) {
            throw new TrustException('trust_root_expired', 'rotate_trust', 'Trust root candidate has expired.', 403);
        }

        $newRoots = TrustRoots::fromTrustSetJson(
            rawTrustSetJson: $proposal->trustSetRawBytes,
            version: $candidate['version'],
            rootKid: $candidate['kid'],
            rootPublicKeyB64: $candidate['publicKeyB64'],
            validFrom: $candidate['validFrom'],
            validUntil: $candidate['validUntil'],
            allowedStudioIssuers: $current->allowedStudioIssuers,
        );

        return new VerifiedTrustRoots(
            version: $candidate['version'],
            previous: $candidate['previous'],
            kid: $candidate['kid'],
            publicKeyB64: $candidate['publicKeyB64'],
            trustSetDigest: $candidate['trustSetDigest'],
            validFrom: $validFrom,
            validUntil: $validUntil,
            roots: $newRoots,
        );
    }
}
