<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\TrustKey;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\Data\VerifiedManifest;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Delivery\Trust\TrustException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReleaseVerifier::class)]
final class ReleaseVerifierTest extends TestCase
{
    /** @var array{php: string, laravel: int, postgresql: int, os: string, architecture: string} */
    private const array PLATFORM = [
        'php' => '8.5',
        'laravel' => 12,
        'postgresql' => 17,
        'os' => 'linux',
        'architecture' => 'x86_64',
    ];

    /** @var ?array{secret: non-empty-string, public: non-empty-string} */
    private ?array $pubKp = null;

    /** @var ?array{secret: non-empty-string, public: non-empty-string} */
    private ?array $studioKp = null;

    private ?EnvelopeVerifier $envelopeVerifier = null;

    private ?ReleaseVerifier $verifier = null;

    protected function setUp(): void
    {
        $this->pubKp = $this->generateKeypair();
        $this->studioKp = $this->generateKeypair();
        $rootKp = $this->generateKeypair();

        $roots = new TrustRoots(
            version: 1,
            rootKid: 'root-1',
            rootPublicKeyB64: base64_encode($rootKp['public']),
            trustSetDigest: hash('sha256', 'release-trust'),
            keys: [
                new TrustKey('pub-1', 'flexcms-publisher', 'release.v1', base64_encode($this->pubKp()['public']), 'release'),
                new TrustKey('stu-1', 'studio-acme', 'release.v1', base64_encode($this->studioKp()['public']), 'studio_release'),
            ],
            testOnly: true,
        );

        $this->envelopeVerifier = new EnvelopeVerifier($roots);
        $this->verifier = new ReleaseVerifier($this->envelopeVerifier());
    }

    public function test_verifies_official_release_manifest(): void
    {
        $env = $this->signEnvelope('release.v1', 'pub-1', $this->baseManifestData(), $this->pubKp()['secret']);
        $payload = $this->envelopeVerifier()->verify($env, VerificationPurpose::Release);

        $manifest = $this->verifier()->verify($payload, $this->expectation());

        self::assertFalse($manifest->isStudio);
        self::assertSame('b1', $manifest->releaseId);
        self::assertSame(10, $manifest->sequence);
        self::assertSame([1, 2], $manifest->readRange);
        self::assertSame([1, 2], $manifest->writeRange);
        self::assertSame(hash('sha256', $env), $manifest->envelopeDigest);
    }

    public function test_rejects_expired_platform_mismatch_and_ungranted_release(): void
    {
        $env = $this->signEnvelope('release.v1', 'pub-1', $this->baseManifestData(), $this->pubKp()['secret']);
        $payload = $this->envelopeVerifier()->verify($env, VerificationPurpose::Release);

        $this->assertThrowsCode(
            'release_expired',
            fn (): VerifiedManifest => $this->verifier()->verify($payload, $this->expectation(now: '2027-02-01T00:00:00Z')),
        );

        // Offline local copy allows expired release
        $offline = $this->verifier()->verify($payload, $this->expectation(now: '2027-02-01T00:00:00Z', offline: true));
        self::assertSame('b1', $offline->releaseId);

        $this->assertThrowsCode(
            'platform_mismatch',
            fn (): VerifiedManifest => $this->verifier()->verify($payload, $this->expectation(platform: array_merge(self::PLATFORM, ['postgresql' => 16]))),
        );
        $this->assertThrowsCode(
            'no_grant',
            fn (): VerifiedManifest => $this->verifier()->verify($payload, $this->expectation(grantedReleases: ['b0'])),
        );
        $this->assertThrowsCode(
            'release_id_mismatch',
            fn (): VerifiedManifest => $this->verifier()->verify($payload, $this->expectation(desiredRelease: 'b2')),
        );
    }

    public function test_rejects_official_release_with_base_fields_or_invalid_fields(): void
    {
        $withBase = array_merge($this->baseManifestData(), [
            'baseReleaseId' => 'b0',
            'baseManifestDigest' => str_repeat('a', 64),
        ]);
        $env = $this->signEnvelope('release.v1', 'pub-1', $withBase, $this->pubKp()['secret']);
        $payload = $this->envelopeVerifier()->verify($env, VerificationPurpose::Release);
        $this->assertThrowsCode('unexpected_base_fields', fn (): VerifiedManifest => $this->verifier()->verify($payload, $this->expectation()));

        $badRange = array_merge($this->baseManifestData(), ['readRange' => [3, 2]]);
        $env2 = $this->signEnvelope('release.v1', 'pub-1', $badRange, $this->pubKp()['secret']);
        $payload2 = $this->envelopeVerifier()->verify($env2, VerificationPurpose::Release);
        $this->assertThrowsCode('invalid_range', fn (): VerifiedManifest => $this->verifier()->verify($payload2, $this->expectation()));

        $badCommit = array_merge($this->baseManifestData(), ['sourceCommit' => str_repeat('Z', 40)]);
        $env3 = $this->signEnvelope('release.v1', 'pub-1', $badCommit, $this->pubKp()['secret']);
        $payload3 = $this->envelopeVerifier()->verify($env3, VerificationPurpose::Release);
        $this->assertThrowsCode('invalid_source_commit', fn (): VerifiedManifest => $this->verifier()->verify($payload3, $this->expectation()));
    }

    public function test_verifies_studio_release_against_signed_base_manifest(): void
    {
        $baseEnv = $this->signEnvelope('release.v1', 'pub-1', $this->baseManifestData(), $this->pubKp()['secret']);
        $studioData = array_merge($this->baseManifestData(), [
            'issuer' => 'studio-acme',
            'kid' => 'stu-1',
            'releaseId' => 'studio-b1',
            'baseReleaseId' => 'b1',
            'baseManifestDigest' => hash('sha256', $baseEnv),
            'readRange' => [1, 2],
            'writeRange' => [1, 1],
        ]);
        $studioEnv = $this->signEnvelope('release.v1', 'stu-1', $studioData, $this->studioKp()['secret']);
        $studioPayload = $this->envelopeVerifier()->verify($studioEnv, VerificationPurpose::StudioRelease);

        $verified = $this->verifier()->verify($studioPayload, $this->expectation(
            allowStudio: true,
            allowedStudioIssuers: ['studio-acme'],
            baseManifestEnvelopeBytes: $baseEnv,
        ));

        self::assertTrue($verified->isStudio);
        self::assertSame('b1', $verified->baseReleaseId);
        self::assertNotNull($verified->baseManifest);
        self::assertSame('b1', $verified->baseManifest->releaseId);
    }

    public function test_rejects_unauthorized_or_tampered_studio_release(): void
    {
        $baseEnv = $this->signEnvelope('release.v1', 'pub-1', $this->baseManifestData(), $this->pubKp()['secret']);
        $studioData = array_merge($this->baseManifestData(), [
            'issuer' => 'studio-acme',
            'kid' => 'stu-1',
            'releaseId' => 'studio-b1',
            'baseReleaseId' => 'b1',
            'baseManifestDigest' => hash('sha256', $baseEnv),
        ]);
        $studioEnv = $this->signEnvelope('release.v1', 'stu-1', $studioData, $this->studioKp()['secret']);
        $studioPayload = $this->envelopeVerifier()->verify($studioEnv, VerificationPurpose::StudioRelease);

        $this->assertThrowsCode(
            'studio_not_authorized',
            fn (): VerifiedManifest => $this->verifier()->verify($studioPayload, $this->expectation(allowStudio: false, baseManifestEnvelopeBytes: $baseEnv)),
        );

        // Tampered schemaPlanDigest
        $badSchema = array_merge($studioData, ['schemaPlanDigest' => str_repeat('f', 64)]);
        $badSchemaEnv = $this->signEnvelope('release.v1', 'stu-1', $badSchema, $this->studioKp()['secret']);
        $badSchemaPayload = $this->envelopeVerifier()->verify($badSchemaEnv, VerificationPurpose::StudioRelease);
        $this->assertThrowsCode(
            'studio_schema_plan_modified',
            fn (): VerifiedManifest => $this->verifier()->verify($badSchemaPayload, $this->expectation(allowStudio: true, allowedStudioIssuers: ['studio-acme'], baseManifestEnvelopeBytes: $baseEnv)),
        );

        // Out-of-bounds read/write range
        $badRange = array_merge($studioData, ['writeRange' => [1, 5]]);
        $badRangeEnv = $this->signEnvelope('release.v1', 'stu-1', $badRange, $this->studioKp()['secret']);
        $badRangePayload = $this->envelopeVerifier()->verify($badRangeEnv, VerificationPurpose::StudioRelease);
        $this->assertThrowsCode(
            'studio_range_incompatible',
            fn (): VerifiedManifest => $this->verifier()->verify($badRangePayload, $this->expectation(allowStudio: true, allowedStudioIssuers: ['studio-acme'], baseManifestEnvelopeBytes: $baseEnv)),
        );
    }

    /** @return array<string, mixed> */
    private function baseManifestData(): array
    {
        return [
            'format' => 'release.v1',
            'issuer' => 'flexcms-publisher',
            'kid' => 'pub-1',
            'product' => 'flexcms',
            'profile' => 'cms',
            'releaseId' => 'b1',
            'sequence' => 10,
            'sourceCommit' => str_repeat('a', 40),
            'packageSetDigest' => str_repeat('1', 64),
            'composerLockDigest' => str_repeat('2', 64),
            'pnpmLockDigest' => str_repeat('3', 64),
            'assetsDigest' => str_repeat('4', 64),
            'registryDigest' => str_repeat('5', 64),
            'schemaPlanDigest' => str_repeat('6', 64),
            'platform' => self::PLATFORM,
            'readRange' => [1, 2],
            'writeRange' => [1, 2],
            'artifactDigest' => str_repeat('7', 64),
            'size' => 4096,
            'expandedSize' => 16384,
            'expiresAt' => '2027-01-15T00:00:00Z',
        ];
    }

    /**
     * @param  array{php: string, laravel: int, postgresql: int, os: string, architecture: string}|null  $platform
     * @param  list<string>  $allowedStudioIssuers
     * @param  list<string>|null  $grantedReleases
     */
    private function expectation(
        string $now = '2026-12-26T00:00:00Z',
        ?array $platform = null,
        bool $allowStudio = false,
        array $allowedStudioIssuers = [],
        ?array $grantedReleases = ['b1'],
        ?string $baseManifestEnvelopeBytes = null,
        bool $offline = false,
        ?string $desiredRelease = null,
    ): ReleaseExpectation {
        return new ReleaseExpectation(
            product: 'flexcms',
            profile: 'cms',
            platform: $platform ?? self::PLATFORM,
            now: new DateTimeImmutable($now),
            allowStudio: $allowStudio,
            allowedStudioIssuers: $allowedStudioIssuers,
            grantedReleases: $grantedReleases,
            baseManifestEnvelopeBytes: $baseManifestEnvelopeBytes,
            offlineLocalCopy: $offline,
            desiredRelease: $desiredRelease,
        );
    }

    /** @return array{secret: non-empty-string, public: non-empty-string} */
    private function generateKeypair(): array
    {
        $kp = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($kp);
        $public = sodium_crypto_sign_publickey($kp);

        return [
            'secret' => $secret,
            'public' => $public,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  non-empty-string  $secretKey
     */
    private function signEnvelope(string $format, string $kid, array $payload, string $secretKey): string
    {
        $rawPayload = CanonicalJson::encode($payload);
        $sig = sodium_crypto_sign_detached('flexcms/'.$format."\x00".$rawPayload, $secretKey);

        return CanonicalJson::encode([
            'format' => $format,
            'kid' => $kid,
            'payloadB64' => base64_encode($rawPayload),
            'signatureB64' => base64_encode($sig),
        ]);
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected TrustException with errorCode '{$expectedCode}'.");
        } catch (TrustException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }

    /** @return array{secret: non-empty-string, public: non-empty-string} */
    private function pubKp(): array
    {
        return $this->pubKp ?? throw new \LogicException('Fixture not initialized.');
    }

    /** @return array{secret: non-empty-string, public: non-empty-string} */
    private function studioKp(): array
    {
        return $this->studioKp ?? throw new \LogicException('Fixture not initialized.');
    }

    private function envelopeVerifier(): EnvelopeVerifier
    {
        return $this->envelopeVerifier ?? throw new \LogicException('Fixture not initialized.');
    }

    private function verifier(): ReleaseVerifier
    {
        return $this->verifier ?? throw new \LogicException('Fixture not initialized.');
    }
}
