<?php

declare(strict_types=1);

namespace Flex\Trust\Verify;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Trust\Verify\Data\TrustKey;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\Data\VerificationPurpose;
use Flex\Trust\Verify\Data\VerifiedPayload;

final readonly class EnvelopeVerifier
{
    private const array ENVELOPE_FIELDS = ['format', 'kid', 'payloadB64', 'signatureB64'];

    public function __construct(
        private TrustRoots $trustRoots,
        private int $maxEnvelopeBytes = CanonicalJson::DEFAULT_MAX_BYTES,
        private int $maxDepth = CanonicalJson::DEFAULT_MAX_DEPTH,
    ) {}

    public function trustRoots(): TrustRoots
    {
        return $this->trustRoots;
    }

    public function verify(
        string $bytes,
        VerificationPurpose $purpose,
        ?DateTimeImmutable $now = null,
        bool $allowExpiredRoot = false,
    ): VerifiedPayload {
        $parsedEnvelope = CanonicalJson::decodeStrictWithShape($bytes, $this->maxEnvelopeBytes, $this->maxDepth);
        $envelope = $parsedEnvelope['value'];
        if (! CanonicalJson::isJsonObject($envelope, $parsedEnvelope['types'], '')) {
            throw new TrustException('invalid_envelope', 'verify_envelope', 'Signed envelope must be a JSON object.', 400);
        }

        $actualKeys = array_keys($envelope);
        foreach ($actualKeys as $key) {
            if (! in_array($key, self::ENVELOPE_FIELDS, true)) {
                throw new TrustException(
                    'unknown_envelope_field',
                    'verify_envelope',
                    "Unexpected envelope field: {$key}.",
                    400,
                    ['field' => $key],
                );
            }
        }
        foreach (self::ENVELOPE_FIELDS as $field) {
            if (! isset($envelope[$field]) || ! is_string($envelope[$field]) || $envelope[$field] === '') {
                throw new TrustException(
                    'missing_envelope_field',
                    'verify_envelope',
                    "Missing or invalid envelope field: {$field}.",
                    400,
                    ['field' => $field],
                );
            }
        }

        $format = $envelope['format'];
        $kid = $envelope['kid'];
        if ($format !== $purpose->format()) {
            throw new TrustException(
                'format_mismatch',
                'verify_envelope',
                "Envelope format '{$format}' does not match expected '{$purpose->format()}'.",
                400,
                ['expected' => $purpose->format(), 'actual' => $format],
            );
        }

        $key = $this->trustRoots->findKey($kid);
        if (! $key instanceof TrustKey) {
            throw new TrustException(
                'unknown_kid',
                'verify_envelope',
                "Unknown signing key id '{$kid}'.",
                403,
                ['kid' => $kid],
            );
        }

        if ($key->format !== $format) {
            throw new TrustException(
                'key_format_mismatch',
                'verify_envelope',
                "Key '{$kid}' is not authorized for format '{$format}'.",
                403,
                ['kid' => $kid, 'format' => $format],
            );
        }

        if ($key->role !== $purpose->role()) {
            throw new TrustException(
                'key_role_mismatch',
                'verify_envelope',
                "Key '{$kid}' role '{$key->role}' does not match required role '{$purpose->role()}'.",
                403,
                ['kid' => $kid, 'expectedRole' => $purpose->role(), 'actualRole' => $key->role],
            );
        }

        if (! $allowExpiredRoot && ($this->trustRoots->validFrom !== null || $this->trustRoots->validUntil !== null)) {
            $this->trustRoots->assertValidAt($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
        }

        $rawPayload = CanonicalJson::decodeBase64Strict($envelope['payloadB64'], 'payloadB64');
        $rawSignature = CanonicalJson::decodeBase64Strict($envelope['signatureB64'], 'signatureB64');

        if (strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new TrustException(
                'invalid_signature_length',
                'verify_envelope',
                'Ed25519 signature must be exactly 64 bytes.',
                400,
                ['kid' => $kid],
            );
        }

        // Verify signature strictly over exact decoded bytes: "flexcms/" + format + 0x00 + rawPayloadBytes
        $message = 'flexcms/'.$format."\x00".$rawPayload;
        if (! sodium_crypto_sign_verify_detached($rawSignature, $message, $key->rawPublicKey)) {
            throw new TrustException(
                'invalid_signature',
                'verify_envelope',
                "Ed25519 signature verification failed for kid '{$kid}'.",
                403,
                ['kid' => $kid, 'format' => $format],
            );
        }

        $parsedPayload = CanonicalJson::decodeStrictWithShape($rawPayload, $this->maxEnvelopeBytes, $this->maxDepth);
        $payloadData = $parsedPayload['value'];
        if (! CanonicalJson::isJsonObject($payloadData, $parsedPayload['types'], '')) {
            throw new TrustException('invalid_payload', 'verify_envelope', 'Signed payload must be a JSON object.', 400);
        }

        if (($payloadData['format'] ?? null) !== $format) {
            throw new TrustException(
                'inner_format_mismatch',
                'verify_envelope',
                'Signed payload format does not match outer envelope format.',
                403,
                ['expected' => $format],
            );
        }
        if (($payloadData['kid'] ?? null) !== $kid) {
            throw new TrustException(
                'inner_kid_mismatch',
                'verify_envelope',
                'Signed payload kid does not match outer envelope kid.',
                403,
                ['expected' => $kid],
            );
        }

        $innerIssuer = $format === 'block-data.v1'
            ? ($payloadData['publisher'] ?? null)
            : ($payloadData['issuer'] ?? null);
        if (! is_string($innerIssuer) || $innerIssuer !== $key->issuer) {
            throw new TrustException(
                'inner_issuer_mismatch',
                'verify_envelope',
                'Signed payload issuer does not match trusted key issuer.',
                403,
                ['kid' => $kid],
            );
        }

        return new VerifiedPayload(
            format: $format,
            kid: $kid,
            issuer: $key->issuer,
            role: $key->role,
            rawEnvelopeBytes: $bytes,
            envelopeDigest: CanonicalJson::sha256($bytes),
            rawPayloadBytes: $rawPayload,
            data: $payloadData,
            jsonTypes: $parsedPayload['types'],
        );
    }
}
