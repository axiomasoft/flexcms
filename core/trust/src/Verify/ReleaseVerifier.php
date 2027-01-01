<?php

declare(strict_types=1);

namespace Flex\Trust\Verify;

use Flex\Trust\Verify\Data\ReleaseExpectation;
use Flex\Trust\Verify\Data\VerificationPurpose;
use Flex\Trust\Verify\Data\VerifiedArchive;
use Flex\Trust\Verify\Data\VerifiedDelivery;
use Flex\Trust\Verify\Data\VerifiedManifest;
use Flex\Trust\Verify\Data\VerifiedPayload;

final readonly class ReleaseVerifier
{
    private const array REQUIRED_FIELDS = [
        'format',
        'issuer',
        'kid',
        'product',
        'profile',
        'releaseId',
        'sequence',
        'sourceCommit',
        'packageSetDigest',
        'composerLockDigest',
        'pnpmLockDigest',
        'assetsDigest',
        'registryDigest',
        'schemaPlanDigest',
        'platform',
        'readRange',
        'writeRange',
        'artifactDigest',
        'size',
        'expandedSize',
        'expiresAt',
    ];

    private const array OPTIONAL_STUDIO_FIELDS = [
        'baseReleaseId',
        'baseManifestDigest',
    ];

    private const array DIGEST_FIELDS = [
        'packageSetDigest',
        'composerLockDigest',
        'pnpmLockDigest',
        'assetsDigest',
        'registryDigest',
        'schemaPlanDigest',
        'artifactDigest',
    ];

    public function __construct(
        private EnvelopeVerifier $envelopeVerifier,
    ) {}

    public function verify(VerifiedPayload $payload, ReleaseExpectation $expectation): VerifiedManifest
    {
        if ($payload->format !== 'release.v1') {
            throw new TrustException('format_mismatch', 'verify_release', 'Expected release.v1 payload.', 400);
        }
        if ($payload->role !== 'release' && $payload->role !== 'studio_release') {
            throw new TrustException('key_role_mismatch', 'verify_release', 'Invalid key role for release.', 403);
        }

        $data = $payload->data;
        $allowed = array_merge(self::REQUIRED_FIELDS, self::OPTIONAL_STUDIO_FIELDS);
        foreach (array_keys($data) as $field) {
            if (! in_array($field, $allowed, true)) {
                throw new TrustException('unknown_field', 'verify_release', "Unexpected release manifest field: {$field}.", 400, ['field' => $field]);
            }
        }
        foreach (self::REQUIRED_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                throw new TrustException('missing_field', 'verify_release', "Missing required release manifest field: {$field}.", 400, ['field' => $field]);
            }
        }

        foreach (['product', 'profile', 'releaseId', 'sourceCommit', 'expiresAt'] as $strField) {
            if (! is_string($data[$strField]) || $data[$strField] === '') {
                throw new TrustException('invalid_field_type', 'verify_release', "Field {$strField} must be a non-empty string.", 400, ['field' => $strField]);
            }
        }
        if (! CanonicalJson::isLowerHex($data['sourceCommit'], 40)) {
            throw new TrustException('invalid_source_commit', 'verify_release', 'sourceCommit must be 40 lowercase hex chars.', 400);
        }
        foreach (self::DIGEST_FIELDS as $digestField) {
            if (! is_string($data[$digestField]) || ! CanonicalJson::isLowerHex($data[$digestField], 64)) {
                throw new TrustException('invalid_digest', 'verify_release', "Field {$digestField} must be 64 lowercase hex chars.", 400, ['field' => $digestField]);
            }
        }
        if (! is_int($data['sequence']) || $data['sequence'] < 1) {
            throw new TrustException('invalid_sequence', 'verify_release', 'Release sequence must be a positive integer.', 400);
        }
        if (! is_int($data['size']) || $data['size'] < 1) {
            throw new TrustException('invalid_size', 'verify_release', 'Release archive size must be a positive integer.', 400);
        }
        if (! is_int($data['expandedSize']) || $data['expandedSize'] < 1) {
            throw new TrustException('invalid_expanded_size', 'verify_release', 'Release expandedSize must be a positive integer.', 400);
        }

        $types = $payload->jsonTypes;
        $platform = $this->validatePlatform($data['platform'], $expectation->platform, $types);
        $readRange = $this->validateRange($data['readRange'], 'readRange', $types);
        $writeRange = $this->validateRange($data['writeRange'], 'writeRange', $types);
        $expiresAt = CanonicalJson::parseRfc3339Utc($data['expiresAt'], 'expiresAt');

        if ($expectation->desiredRelease !== null && $data['releaseId'] !== $expectation->desiredRelease) {
            throw new TrustException(
                'release_id_mismatch',
                'verify_release',
                "Release '{$data['releaseId']}' does not match desired release '{$expectation->desiredRelease}'.",
                403,
                ['expected' => $expectation->desiredRelease, 'actual' => $data['releaseId']],
            );
        }

        if ($data['product'] !== $expectation->product) {
            throw new TrustException(
                'product_mismatch',
                'verify_release',
                "Release product '{$data['product']}' does not match expected '{$expectation->product}'.",
                403,
                ['expected' => $expectation->product, 'actual' => $data['product']],
            );
        }
        if ($data['profile'] !== $expectation->profile) {
            throw new TrustException(
                'profile_mismatch',
                'verify_release',
                "Release profile '{$data['profile']}' does not match expected '{$expectation->profile}'.",
                403,
                ['expected' => $expectation->profile, 'actual' => $data['profile']],
            );
        }
        if (! $expectation->offlineLocalCopy) {
            $this->envelopeVerifier->trustRoots()->assertValidAt($expectation->now);
        }
        if (! $expectation->offlineLocalCopy && $expectation->now >= $expiresAt) {
            throw new TrustException(
                'release_expired',
                'verify_release',
                "Release '{$data['releaseId']}' expired at {$data['expiresAt']}.",
                403,
                ['releaseId' => $data['releaseId']],
            );
        }

        $isStudio = $payload->role === 'studio_release';
        $hasBaseRelease = array_key_exists('baseReleaseId', $data);
        $hasBaseDigest = array_key_exists('baseManifestDigest', $data);
        $baseManifest = null;
        $baseReleaseId = null;
        $baseManifestDigest = null;

        if (! $isStudio) {
            if ($hasBaseRelease || $hasBaseDigest) {
                throw new TrustException(
                    'unexpected_base_fields',
                    'verify_release',
                    'Official publisher release must not declare baseReleaseId or baseManifestDigest.',
                    400,
                );
            }
            if ($expectation->grantedReleases !== null && ! in_array($data['releaseId'], $expectation->grantedReleases, true)) {
                throw new TrustException(
                    'no_grant',
                    'verify_release',
                    "Release '{$data['releaseId']}' is not in grantedReleases.",
                    403,
                    ['releaseId' => $data['releaseId']],
                );
            }
        } else {
            if (! $expectation->allowStudio || ! in_array($payload->issuer, $expectation->allowedStudioIssuers, true)) {
                throw new TrustException(
                    'studio_not_authorized',
                    'verify_release',
                    "Studio issuer '{$payload->issuer}' is not authorized for this installation.",
                    403,
                    ['issuer' => $payload->issuer],
                );
            }
            if (! $hasBaseRelease || ! $hasBaseDigest) {
                throw new TrustException(
                    'missing_base_fields',
                    'verify_release',
                    'Studio release must declare both baseReleaseId and baseManifestDigest.',
                    400,
                );
            }
            if (! is_string($data['baseReleaseId']) || $data['baseReleaseId'] === '') {
                throw new TrustException('invalid_field_type', 'verify_release', 'baseReleaseId must be a non-empty string.', 400);
            }
            if (! is_string($data['baseManifestDigest']) || ! CanonicalJson::isLowerHex($data['baseManifestDigest'], 64)) {
                throw new TrustException('invalid_digest', 'verify_release', 'baseManifestDigest must be 64 lowercase hex chars.', 400);
            }
            $baseReleaseId = $data['baseReleaseId'];
            $baseManifestDigest = $data['baseManifestDigest'];

            if ($data['releaseId'] === $baseReleaseId) {
                throw new TrustException(
                    'studio_release_id_collision',
                    'verify_release',
                    'Studio releaseId must differ from baseReleaseId.',
                    400,
                );
            }
            if ($expectation->baseManifestEnvelopeBytes === null || $expectation->baseManifestEnvelopeBytes === '') {
                throw new TrustException(
                    'missing_base_manifest',
                    'verify_release',
                    'Studio release requires signed base publisher manifest bytes.',
                    400,
                );
            }

            // Independently verify base publisher manifest with official release role
            $basePayload = $this->envelopeVerifier->verify(
                $expectation->baseManifestEnvelopeBytes,
                VerificationPurpose::Release,
                $expectation->now,
                $expectation->offlineLocalCopy,
            );
            $baseExpectation = new ReleaseExpectation(
                product: $expectation->product,
                profile: $expectation->profile,
                platform: $expectation->platform,
                now: $expectation->now,
                allowStudio: false,
                allowedStudioIssuers: [],
                grantedReleases: $expectation->grantedReleases,
                baseManifestEnvelopeBytes: null,
                offlineLocalCopy: $expectation->offlineLocalCopy,
                desiredRelease: $baseReleaseId,
            );
            $baseManifest = $this->verify($basePayload, $baseExpectation);

            if ($baseManifest->releaseId !== $baseReleaseId) {
                throw new TrustException(
                    'base_release_mismatch',
                    'verify_release',
                    "Studio baseReleaseId '{$baseReleaseId}' does not match verified base manifest '{$baseManifest->releaseId}'.",
                    403,
                    ['expected' => $baseReleaseId, 'actual' => $baseManifest->releaseId],
                );
            }
            if (! hash_equals($baseManifest->envelopeDigest, $baseManifestDigest)) {
                throw new TrustException(
                    'base_manifest_mismatch',
                    'verify_release',
                    'Studio baseManifestDigest does not match verified base publisher manifest envelope digest.',
                    403,
                    ['releaseId' => $data['releaseId'], 'baseReleaseId' => $baseReleaseId],
                );
            }
            if (! hash_equals($baseManifest->schemaPlanDigest, $data['schemaPlanDigest'])) {
                throw new TrustException(
                    'studio_schema_plan_modified',
                    'verify_release',
                    'Studio release must not alter pinned publisher schemaPlanDigest.',
                    403,
                    ['releaseId' => $data['releaseId'], 'baseReleaseId' => $baseReleaseId],
                );
            }
            if ($readRange[0] < $baseManifest->readRange[0] || $readRange[1] > $baseManifest->readRange[1]
                || $writeRange[0] < $baseManifest->writeRange[0] || $writeRange[1] > $baseManifest->writeRange[1]) {
                throw new TrustException(
                    'studio_range_incompatible',
                    'verify_release',
                    'Studio release schema read/write range violates base publisher release compatibility bounds.',
                    403,
                    ['releaseId' => $data['releaseId'], 'baseReleaseId' => $baseReleaseId],
                );
            }
        }

        return new VerifiedManifest(
            format: $payload->format,
            issuer: $payload->issuer,
            kid: $payload->kid,
            product: $data['product'],
            profile: $data['profile'],
            releaseId: $data['releaseId'],
            baseReleaseId: $baseReleaseId,
            baseManifestDigest: $baseManifestDigest,
            sequence: $data['sequence'],
            sourceCommit: $data['sourceCommit'],
            packageSetDigest: $data['packageSetDigest'],
            composerLockDigest: $data['composerLockDigest'],
            pnpmLockDigest: $data['pnpmLockDigest'],
            assetsDigest: $data['assetsDigest'],
            registryDigest: $data['registryDigest'],
            schemaPlanDigest: $data['schemaPlanDigest'],
            platform: $platform,
            readRange: $readRange,
            writeRange: $writeRange,
            artifactDigest: $data['artifactDigest'],
            size: $data['size'],
            expandedSize: $data['expandedSize'],
            expiresAt: $expiresAt,
            envelopeDigest: $payload->envelopeDigest,
            isStudio: $isStudio,
            baseManifest: $baseManifest,
        );
    }

    /**
     * @param  array{php: string, laravel: int, postgresql: int, os: string, architecture: string}  $expected
     * @param  array<string, 'object'|'array'>  $types
     * @return array{php: string, laravel: int, postgresql: int, os: string, architecture: string}
     */
    private function validatePlatform(mixed $raw, array $expected, array $types): array
    {
        if (! CanonicalJson::isJsonObject($raw, $types, '/platform')) {
            throw new TrustException('invalid_platform', 'verify_release', 'Manifest platform must be a JSON object.', 400);
        }
        $required = ['php', 'laravel', 'postgresql', 'os', 'architecture'];
        foreach (array_keys($raw) as $field) {
            if (! in_array($field, $required, true)) {
                throw new TrustException('unknown_field', 'verify_release', "Unknown platform field: {$field}.", 400);
            }
        }
        foreach ($required as $field) {
            if (! array_key_exists($field, $raw)) {
                throw new TrustException('missing_field', 'verify_release', "Missing platform field: {$field}.", 400);
            }
        }
        if (! is_string($raw['php']) || ! is_int($raw['laravel']) || ! is_int($raw['postgresql'])
            || ! is_string($raw['os']) || ! is_string($raw['architecture'])) {
            throw new TrustException('invalid_platform', 'verify_release', 'Invalid platform field types.', 400);
        }

        foreach ($required as $field) {
            if ($raw[$field] !== $expected[$field]) {
                throw new TrustException(
                    'platform_mismatch',
                    'verify_release',
                    "Manifest platform.{$field} does not match target environment.",
                    403,
                    ['field' => $field],
                );
            }
        }

        return [
            'php' => $raw['php'],
            'laravel' => $raw['laravel'],
            'postgresql' => $raw['postgresql'],
            'os' => $raw['os'],
            'architecture' => $raw['architecture'],
        ];
    }

    /**
     * @param  array<string, 'object'|'array'>  $types
     * @return array{0: int, 1: int}
     */
    private function validateRange(mixed $raw, string $field, array $types): array
    {
        if (! CanonicalJson::isJsonList($raw, $types, '/'.$field) || count($raw) !== 2
            || ! is_int($raw[0]) || ! is_int($raw[1]) || $raw[0] < 1 || $raw[1] < $raw[0]) {
            throw new TrustException('invalid_range', 'verify_release', "Field {$field} must be a [min, max] positive integer pair.", 400, ['field' => $field]);
        }

        return [$raw[0], $raw[1]];
    }

    /**
     * Verifies a downloaded ZIP release archive against the signed manifest (and optional delivery grant).
     * Replaces the removed duplicate installer ArtifactVerifier.
     */
    public function verifyArchive(
        VerifiedManifest $manifest,
        string $archivePath,
        ?VerifiedDelivery $delivery = null,
        ?\DateTimeImmutable $now = null,
    ): VerifiedArchive {
        if ($delivery instanceof VerifiedDelivery
            && $now instanceof \DateTimeImmutable
            && $now >= $delivery->validUntil) {
            throw new TrustException(
                'renew_delivery',
                'verify_delivery',
                "Delivery grant '{$delivery->grantId}' expired at {$delivery->validUntil->format('Y-m-d\TH:i:s\Z')}.",
                403,
                ['grantId' => $delivery->grantId],
            );
        }

        if (! is_file($archivePath) || is_link($archivePath)) {
            throw new TrustException(
                'archive_missing',
                'verify_archive',
                'Downloaded archive file does not exist.',
                400,
            );
        }

        clearstatcache(true, $archivePath);
        $actualSize = filesize($archivePath);
        if ($actualSize === false || $actualSize !== $manifest->size) {
            throw new TrustException(
                'archive_size_mismatch',
                'verify_archive',
                "Archive size mismatch: expected {$manifest->size} bytes, got ".($actualSize === false ? 'unknown' : (string) $actualSize).'.',
                400,
                ['expectedSize' => $manifest->size, 'actualSize' => $actualSize === false ? -1 : $actualSize],
            );
        }

        $actualHash = hash_file('sha256', $archivePath);
        if (! is_string($actualHash) || ! hash_equals($manifest->artifactDigest, $actualHash)) {
            throw new TrustException(
                'archive_digest_mismatch',
                'verify_archive',
                'Archive SHA-256 digest does not match signed release manifest.',
                403,
            );
        }

        if ($delivery instanceof VerifiedDelivery && ! hash_equals($delivery->digest, $actualHash)) {
            throw new TrustException(
                'delivery_digest_mismatch',
                'verify_archive',
                'Archive SHA-256 digest does not match signed delivery grant.',
                403,
            );
        }

        $zip = new \ZipArchive;
        $openCode = $zip->open($archivePath, \ZipArchive::CHECKCONS);
        if ($openCode !== true) {
            throw new TrustException(
                'archive_corrupt',
                'verify_archive',
                "Archive failed ZIP structural integrity check (code {$openCode}).",
                400,
            );
        }

        $entryCount = $zip->numFiles;
        $zip->close();

        if ($entryCount < 1) {
            throw new TrustException(
                'archive_empty',
                'verify_archive',
                'Release archive contains no entries.',
                400,
            );
        }

        return new VerifiedArchive(
            archivePath: $archivePath,
            size: $actualSize,
            sha256: $actualHash,
            releaseId: $manifest->releaseId,
            entryCount: $entryCount,
        );
    }
}
