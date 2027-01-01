<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\Data\ReleaseExpectation;
use Flex\Trust\Verify\Data\RootProposal;
use Flex\Trust\Verify\Data\TrustKey;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\Data\VerificationPurpose;
use Flex\Trust\Verify\Data\VerifiedManifest;
use Flex\Trust\Verify\Data\VerifiedPayload;
use Flex\Trust\Verify\EnvelopeVerifier;
use Flex\Trust\Verify\ReleaseVerifier;
use Flex\Trust\Verify\RotateTrust;
use Flex\Trust\Verify\TrustException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Publisher\PublisherKeyring;

final class TrustRootValidityWindowTest extends TestCase
{
    /** @var array{php: string, laravel: int, postgresql: int, os: string, architecture: string} */
    private const array PLATFORM = [
        'php' => '8.5',
        'laravel' => 13,
        'postgresql' => 17,
        'os' => 'linux',
        'architecture' => 'x86_64',
    ];

    public function test_rejects_inverted_or_empty_validity_window(): void
    {
        $rootKp = sodium_crypto_sign_keypair();
        $rootPub = base64_encode(sodium_crypto_sign_publickey($rootKp));

        foreach ([
            ['2027-01-01T00:00:00Z', '2027-01-01T00:00:00Z'],
            ['2027-02-01T00:00:00Z', '2027-01-01T00:00:00Z'],
        ] as [$from, $until]) {
            try {
                new TrustRoots(
                    version: 1,
                    rootKid: 'root-1',
                    rootPublicKeyB64: $rootPub,
                    trustSetDigest: str_repeat('a', 64),
                    keys: [],
                    testOnly: true,
                    validFrom: $from,
                    validUntil: $until,
                );
                self::fail('Expected invalid_trust_validity_window.');
            } catch (TrustException $e) {
                self::assertSame('invalid_trust_validity_window', $e->errorCode);
            }
        }
    }

    public function test_envelope_verifier_enforces_root_window_for_new_artifacts_and_allows_installed(): void
    {
        $kr = PublisherKeyring::generate(1);
        $roots = $this->rootsWithWindow($kr, '2026-06-01T00:00:00Z', '2026-12-01T00:00:00Z');
        $verifier = new EnvelopeVerifier($roots);

        $before = new DateTimeImmutable('2026-05-31T23:59:59Z', new DateTimeZone('UTC'));
        $inside = new DateTimeImmutable('2026-09-01T00:00:00Z', new DateTimeZone('UTC'));
        $exactExpiry = new DateTimeImmutable('2026-12-01T00:00:00Z', new DateTimeZone('UTC'));
        $after = new DateTimeImmutable('2026-12-02T00:00:00Z', new DateTimeZone('UTC'));

        $envelopes = [
            ['release', VerificationPurpose::Release, ['format' => 'release.v1', 'kid' => $kr->keyForRole('release')['kid'], 'issuer' => 'issuer-test', 'releaseId' => 'r1']],
            ['studio_release', VerificationPurpose::StudioRelease, ['format' => 'release.v1', 'kid' => $kr->keyForRole('studio_release')['kid'], 'issuer' => 'studio-test', 'releaseId' => 's1']],
            ['entitlement', VerificationPurpose::Entitlement, ['format' => 'entitlement.v1', 'kid' => $kr->keyForRole('entitlement')['kid'], 'issuer' => 'issuer-test', 'receiptId' => 'rec-1']],
            ['delivery', VerificationPurpose::Delivery, ['format' => 'delivery.v1', 'kid' => $kr->keyForRole('delivery')['kid'], 'issuer' => 'catalog-test', 'grantId' => 'dlv-1']],
            ['block_data', VerificationPurpose::BlockData, ['format' => 'block-data.v1', 'kid' => $kr->keyForRole('block_data')['kid'], 'publisher' => 'issuer-test', 'packageId' => 'pkg-1']],
        ];

        foreach ($envelopes as [$role, $purpose, $payload]) {
            $raw = $kr->signEnvelope($role, $payload);

            // Valid inside window
            $verified = $verifier->verify($raw, $purpose, $inside);
            self::assertSame($purpose->format(), $verified->format);

            // Refused before validFrom
            $this->assertTrustCode('trust_root_not_yet_valid', static fn (): VerifiedPayload => $verifier->verify($raw, $purpose, $before));

            // Refused at exact validUntil and after validUntil
            $this->assertTrustCode('trust_root_expired', static fn (): VerifiedPayload => $verifier->verify($raw, $purpose, $exactExpiry));
            $this->assertTrustCode('trust_root_expired', static fn (): VerifiedPayload => $verifier->verify($raw, $purpose, $after));

            // Already-installed artifacts keep verifying even after root expires
            $installed = $verifier->verify($raw, $purpose, $after, allowExpiredRoot: true);
            self::assertSame($purpose->format(), $installed->format);

            // Tampered signature is still rejected even when allowExpiredRoot is true
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $sig = is_string($decoded['signatureB64'] ?? null) ? $decoded['signatureB64'] : '';
            $decoded['signatureB64'] = base64_encode(str_repeat("\x00", 64));
            self::assertNotSame($sig, $decoded['signatureB64']);
            $tampered = CanonicalJson::encode($decoded);
            $this->assertTrustCode('invalid_signature', static fn (): VerifiedPayload => $verifier->verify($tampered, $purpose, $after, allowExpiredRoot: true));
        }
    }

    public function test_release_verifier_refuses_new_release_under_expired_root_and_allows_offline_installed(): void
    {
        $kr = PublisherKeyring::generate(1);
        $roots = $this->rootsWithWindow($kr, '2026-06-01T00:00:00Z', '2026-12-01T00:00:00Z');
        $envVerifier = new EnvelopeVerifier($roots);
        $relVerifier = new ReleaseVerifier($envVerifier);

        $raw = $kr->signEnvelope('release', [
            'format' => 'release.v1',
            'issuer' => 'issuer-test',
            'kid' => $kr->keyForRole('release')['kid'],
            'product' => 'flexcms',
            'profile' => 'cms',
            'releaseId' => 'r1',
            'sequence' => 1,
            'sourceCommit' => str_repeat('a', 40),
            'packageSetDigest' => str_repeat('b', 64),
            'composerLockDigest' => str_repeat('c', 64),
            'pnpmLockDigest' => str_repeat('d', 64),
            'assetsDigest' => str_repeat('e', 64),
            'registryDigest' => str_repeat('f', 64),
            'schemaPlanDigest' => str_repeat('1', 64),
            'platform' => self::PLATFORM,
            'readRange' => [1, 1],
            'writeRange' => [1, 1],
            'artifactDigest' => str_repeat('2', 64),
            'size' => 1024,
            'expandedSize' => 2048,
            'expiresAt' => '2027-06-01T00:00:00Z',
        ]);

        $afterRootExpiry = new DateTimeImmutable('2026-12-15T00:00:00Z', new DateTimeZone('UTC'));

        // Even if caller bypassed EnvelopeVerifier's clock check, ReleaseVerifier refuses new release.
        $payload = $envVerifier->verify($raw, VerificationPurpose::Release, $afterRootExpiry, allowExpiredRoot: true);
        $this->assertTrustCode('trust_root_expired', static fn (): VerifiedManifest => $relVerifier->verify($payload, new ReleaseExpectation(
            product: 'flexcms',
            profile: 'cms',
            platform: self::PLATFORM,
            now: $afterRootExpiry,
            offlineLocalCopy: false,
            desiredRelease: 'r1',
        )));

        // Already-installed release (offlineLocalCopy: true) continues verifying cleanly.
        $installed = $relVerifier->verify($payload, new ReleaseExpectation(
            product: 'flexcms',
            profile: 'cms',
            platform: self::PLATFORM,
            now: $afterRootExpiry,
            offlineLocalCopy: true,
            desiredRelease: 'r1',
        ));
        self::assertSame('r1', $installed->releaseId);
    }

    public function test_expiry_warning_window_boundaries_and_rotation_from_expired_root(): void
    {
        $kr1 = PublisherKeyring::generate(1);
        $kr2 = PublisherKeyring::generate(2);
        $expiredV1 = $this->rootsWithWindow($kr1, '2026-01-01T00:00:00Z', '2026-12-01T00:00:00Z');

        self::assertFalse($expiredV1->isExpiringWithin(new DateTimeImmutable('2026-10-31T23:59:59Z')));
        self::assertTrue($expiredV1->isExpiringWithin(new DateTimeImmutable('2026-11-01T00:00:00Z')));
        self::assertTrue($expiredV1->isExpiringWithin(new DateTimeImmutable('2026-11-30T00:00:00Z')));
        self::assertFalse($expiredV1->isExpiringWithin(new DateTimeImmutable('2026-12-01T00:00:00Z')));
        self::assertFalse($expiredV1->isExpiringWithin(new DateTimeImmutable('2026-12-10T00:00:00Z')));

        // An expired v1 root can still execute dual-signed rotation to a valid v2 root.
        $rotation = $kr1->signRootRotation($kr2, '2026-12-01T00:00:00Z', '2027-12-01T00:00:00Z');
        /** @var string $payloadB64 */
        $payloadB64 = $rotation['payloadB64'];
        /** @var list<array{kid: string, signatureB64: string}> $signatures */
        $signatures = $rotation['signatures'];
        /** @var string $trustSetRawBytes */
        $trustSetRawBytes = $rotation['trustSetRawBytes'];
        $verifiedV2 = (new RotateTrust)->verify(
            $expiredV1,
            new RootProposal($payloadB64, $signatures, $trustSetRawBytes),
            new DateTimeImmutable('2026-12-15T00:00:00Z'),
        );
        self::assertSame(2, $verifiedV2->version);
    }

    private function rootsWithWindow(PublisherKeyring $kr, string $validFrom, string $validUntil): TrustRoots
    {
        $base = $kr->trustRoots(['studio-test']);
        $keys = array_map(static fn (TrustKey $k): TrustKey => $k, $base->keys);

        return new TrustRoots(
            version: $base->version,
            rootKid: $base->rootKid,
            rootPublicKeyB64: $base->rootPublicKeyB64,
            trustSetDigest: $base->trustSetDigest,
            keys: $keys,
            testOnly: $base->testOnly,
            validFrom: $validFrom,
            validUntil: $validUntil,
            allowedStudioIssuers: $base->allowedStudioIssuers,
        );
    }

    /** @param callable(): mixed $fn */
    private function assertTrustCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected TrustException({$expectedCode}).");
        } catch (TrustException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }
}
