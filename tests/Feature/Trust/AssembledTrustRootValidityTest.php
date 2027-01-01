<?php

declare(strict_types=1);

namespace Tests\Feature\Trust;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Bootstrapper\Data\DatabaseConnectionSpec;
use Flex\Bootstrapper\Data\SetupInput;
use Flex\Bootstrapper\HttpTransport;
use Flex\Setup\Bootstrap\SetupActivationFlow;
use Flex\System\Release\TrustRootsDoctorCheck;
use Flex\Trust\Clients\ApplyReceipt;
use Flex\Trust\Clients\Data\InstallLocation;
use Flex\Trust\Clients\PrivateState;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\EnvelopeVerifier;
use Flex\Trust\Verify\ReleaseVerifier;
use Flex\Trust\Verify\SequenceGuard;
use Flex\Trust\Verify\TrustException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\Publisher\PublisherKeyring;

/**
 * A-03 assembled PG17 verification (zero container doubles):
 * - SetupActivationFlow refuses new releases under an expired root while keeping already-installed
 *   local releases verifiable.
 * - flex:doctor warns 30 days ahead of expiry (exit 0), errors when expired or not yet valid (exit 1),
 *   and passes cleanly when well within the validity window.
 */
final class AssembledTrustRootValidityTest extends AssembledAppTestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms_a03_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            (new Filesystem)->deleteDirectory($this->tmpDir);
        }
        parent::tearDown();
    }

    public function test_setup_activation_flow_refuses_new_release_under_expired_root_but_keeps_installed_verifiable(): void
    {
        $kr = PublisherKeyring::generate(1);
        $base = $kr->trustRoots(['studio-test']);
        $roots = new TrustRoots(
            version: $base->version,
            rootKid: $base->rootKid,
            rootPublicKeyB64: $base->rootPublicKeyB64,
            trustSetDigest: $base->trustSetDigest,
            keys: $base->keys,
            testOnly: $base->testOnly,
            validFrom: '2026-01-01T00:00:00Z',
            validUntil: '2026-12-01T00:00:00Z',
            allowedStudioIssuers: $base->allowedStudioIssuers,
        );

        $platform = [
            'php' => '8.5',
            'laravel' => 13,
            'postgresql' => 17,
            'os' => 'linux',
            'architecture' => php_uname('m'),
        ];

        $manifestRaw = $kr->signEnvelope('release', [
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
            'platform' => $platform,
            'readRange' => [1, 1],
            'writeRange' => [1, 1],
            'artifactDigest' => str_repeat('2', 64),
            'size' => 1024,
            'expandedSize' => 2048,
            'expiresAt' => '2027-06-01T00:00:00Z',
        ]);

        $flow = new SetupActivationFlow($roots, new PrivateState, new HttpTransport, new SequenceGuard, new ApplyReceipt);
        $envVerifier = new EnvelopeVerifier($roots);
        $relVerifier = new ReleaseVerifier($envVerifier);
        $dbSpec = new DatabaseConnectionSpec('127.0.0.1', 5432, 'app', 'user', 'pass', 'marker');
        $input = new SetupInput(
            installationId: $this->installationId,
            activationId: '01950000-0000-7000-8000-000000000010',
            operationId: '01950000-0000-7000-8000-000000000011',
            profile: 'cms',
            product: 'flexcms',
            domain: 'a03.example.test',
            desiredRelease: 'r1',
            testMode: true,
            location: new InstallLocation($this->tmpDir.'/install'),
            appDb: $dbSpec,
            controlDb: $dbSpec,
            activationKey: 'act-test',
            adminEmail: 'admin@example.test',
            adminPassword: 'secret-password-123',
            issuerBaseUrl: 'https://issuer.test',
            catalogBaseUrl: 'https://catalog.test',
        );

        $afterExpiry = new DateTimeImmutable('2026-12-10T00:00:00Z', new DateTimeZone('UTC'));

        // New release from catalog (offlineLocalCopy: false) is refused.
        try {
            $flow->verifyManifestBytes(
                $manifestRaw,
                null,
                $roots,
                $envVerifier,
                $relVerifier,
                $input,
                $platform,
                $afterExpiry,
                [],
                ['r1'],
                false,
            );
            self::fail('Expected trust_root_expired for new release.');
        } catch (TrustException $e) {
            self::assertSame('trust_root_expired', $e->errorCode);
        }

        // Already-installed local release (offlineLocalCopy: true) continues verifying.
        $verified = $flow->verifyManifestBytes(
            $manifestRaw,
            null,
            $roots,
            $envVerifier,
            $relVerifier,
            $input,
            $platform,
            $afterExpiry,
            [],
            ['r1'],
            true,
        );
        self::assertSame('r1', $verified->releaseId);
    }

    public function test_doctor_reports_trust_root_expiry_30_days_ahead_and_errors_when_expired_or_not_yet_valid(): void
    {
        $kr = PublisherKeyring::generate(1);
        $base = $kr->trustRoots(['studio-test']);
        $trustPath = $this->tmpDir.'/trust-roots.json';
        $this->app['config']->set('flexcms.deployment.trust_roots_path', $trustPath);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $writeWindow = static function (string $from, string $until) use ($base, $trustPath): void {
            $roots = new TrustRoots(
                version: $base->version,
                rootKid: $base->rootKid,
                rootPublicKeyB64: $base->rootPublicKeyB64,
                trustSetDigest: $base->trustSetDigest,
                keys: $base->keys,
                testOnly: $base->testOnly,
                validFrom: $from,
                validUntil: $until,
                allowedStudioIssuers: $base->allowedStudioIssuers,
            );
            file_put_contents($trustPath, json_encode($roots->toArray(), JSON_THROW_ON_ERROR));
        };

        $fmt = static fn (DateTimeImmutable $dt): string => $dt->format('Y-m-d\TH:i:s\Z');

        // 1. +45 days: clean, zero warnings, zero errors
        $writeWindow($fmt($now->modify('-10 days')), $fmt($now->modify('+45 days')));
        $exitClean = Artisan::call('flex:doctor', ['--public-path' => $this->tmpDir, '--json' => true]);
        $cleanRaw = trim(Artisan::output());
        self::assertSame(0, $exitClean, $cleanRaw);
        $clean = json_decode($cleanRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($clean);
        self::assertTrue($clean['ok']);
        self::assertSame([], $clean['errors']);
        self::assertSame([], $clean['warnings']);

        // 2. +15 days: exit 0, warning emitted in both JSON and text output
        $writeWindow($fmt($now->modify('-10 days')), $fmt($now->modify('+15 days')));
        $exitWarn = Artisan::call('flex:doctor', ['--public-path' => $this->tmpDir, '--json' => true]);
        $warnRaw = trim(Artisan::output());
        self::assertSame(0, $exitWarn, $warnRaw);
        $warn = json_decode($warnRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($warn);
        self::assertTrue($warn['ok']);
        self::assertSame([], $warn['errors']);
        self::assertIsArray($warn['warnings']);
        self::assertCount(1, $warn['warnings']);
        self::assertStringContainsString('trust_root_expiring_soon', (string) $warn['warnings'][0]);

        $exitWarnText = Artisan::call('flex:doctor', ['--public-path' => $this->tmpDir]);
        $warnText = Artisan::output();
        self::assertSame(0, $exitWarnText, $warnText);
        self::assertStringContainsString('trust_root_expiring_soon', $warnText);

        // 3. -1 hour (expired): exit 1, error trust_root_expired
        $writeWindow($fmt($now->modify('-30 days')), $fmt($now->modify('-1 hour')));
        $exitExpired = Artisan::call('flex:doctor', ['--public-path' => $this->tmpDir, '--json' => true]);
        $expiredRaw = trim(Artisan::output());
        self::assertSame(1, $exitExpired, $expiredRaw);
        $expired = json_decode($expiredRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($expired);
        self::assertFalse($expired['ok']);
        self::assertIsArray($expired['errors']);
        self::assertStringContainsString('trust_root_expired', implode("\n", array_map(strval(...), $expired['errors'])));

        // 4. validFrom +1 day (not yet valid): exit 1, error trust_root_not_yet_valid
        $writeWindow($fmt($now->modify('+1 day')), $fmt($now->modify('+60 days')));
        $exitFuture = Artisan::call('flex:doctor', ['--public-path' => $this->tmpDir, '--json' => true]);
        $futureRaw = trim(Artisan::output());
        self::assertSame(1, $exitFuture, $futureRaw);
        $future = json_decode($futureRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($future);
        self::assertFalse($future['ok']);
        self::assertIsArray($future['errors']);
        self::assertStringContainsString('trust_root_not_yet_valid', implode("\n", array_map(strval(...), $future['errors'])));

        // Direct check instance sanity (injected clock)
        $check = new TrustRootsDoctorCheck($trustPath, static fn (): DateTimeImmutable => $now);
        self::assertNotEmpty($check->check());
    }
}
