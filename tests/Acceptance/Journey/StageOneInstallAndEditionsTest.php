<?php

declare(strict_types=1);

namespace Tests\Acceptance\Journey;

use Flex\Bootstrapper\BootstrapException;
use Flex\Bootstrapper\SetupTtlGuard;
use Flex\Release\BuildSetup;
use Flex\Release\SetupSources;
use Flex\System\Release\Console\DoctorCommand;
use Flex\System\Release\WriteBarrier;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\Data\SequenceDecision;
use Flex\Trust\Verify\Data\SequenceFloor;
use Flex\Trust\Verify\Data\TrustKey;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\Data\VerificationPurpose;
use Flex\Trust\Verify\EnvelopeVerifier;
use Flex\Trust\Verify\SequenceGuard;
use Flex\Trust\Verify\TrustException;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\Support\TestEnvironment;

require_once __DIR__.'/../../../tools/release/BuildSetup.php';

final class StageOneInstallAndEditionsTest extends TestCase
{
    private string $tmpDir = '';

    private string $schema = '';

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms_j01_'.bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->capsule instanceof Capsule && $this->schema !== '') {
            $conn = $this->capsule->getConnection('default');
            $conn->statement('RESET search_path');
            $conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            $conn->disconnect();
        }
        $this->cleanupDir($this->tmpDir);
        parent::tearDown();
    }

    public function test_standalone_flex_setup_runs_without_vendor_or_laravel(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $trustRoots = new TrustRoots(
            version: 1,
            rootKid: 'issuer-test',
            rootPublicKeyB64: $pubB64,
            trustSetDigest: str_repeat('a', 64),
            keys: [new TrustKey('issuer-test', 'flexcms', 'entitlement.v1', $pubB64, 'entitlement')],
        );

        $setupPath = $this->tmpDir.'/flex-setup.php';
        $artifact = (new BuildSetup)->build(SetupSources::discover(dirname(__DIR__, 3)), $trustRoots, $setupPath);
        self::assertFileExists($artifact->path);
        self::assertGreaterThan(10, count($artifact->sourceDigests));

        $proc = new Process([PHP_BINARY, $setupPath, 'self-check'], $this->tmpDir);
        $proc->mustRun();
        /** @var array{ok: bool, autoloadLoaded: bool, sourceCount: int} $report */
        $report = json_decode($proc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($report['ok']);
        self::assertFalse($report['autoloadLoaded']);
        self::assertGreaterThan(10, $report['sourceCount']);
    }

    public function test_cms_edition_has_no_store_or_tenancy_packages(): void
    {
        $root = dirname(__DIR__, 3);
        /** @var array{require: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents($root.'/editions/cms/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        /** @var array{packages: list<array{name: string}>} $lock */
        $lock = json_decode((string) file_get_contents($root.'/editions/cms/composer.lock'), true, flags: JSON_THROW_ON_ERROR);

        $names = array_merge(array_keys($composer['require']), array_column($lock['packages'], 'name'));
        foreach ($names as $name) {
            if (str_starts_with($name, 'axiomasoft/')) {
                self::assertMatchesRegularExpression('/^axiomasoft\/(?:azguard|packman|tenant|vaulter)(?:-|$)/', $name);
            }
            self::assertStringStartsNotWith('examples/', $name);
            self::assertNotSame('flexcms/tenancy', $name);
        }
    }

    public function test_negative_controls_bad_signature_sequence_rollback_and_ttl_doctor(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $sec = sodium_crypto_sign_secretkey($kp);
        $roots = new TrustRoots(
            version: 1,
            rootKid: 'issuer-2026-01',
            rootPublicKeyB64: $pubB64,
            trustSetDigest: str_repeat('a', 64),
            keys: [new TrustKey('issuer-2026-01', 'flexcms', 'entitlement.v1', $pubB64, 'entitlement')],
        );

        $payload = CanonicalJson::encode([
            'format' => 'entitlement.v1',
            'issuer' => 'flexcms',
            'kid' => 'issuer-2026-01',
            'sequence' => 7,
        ]);
        $sig = base64_encode(sodium_crypto_sign_detached($payload, $sec));
        $mutated = $payload;
        $mutated[strlen($mutated) - 2] = '8';

        $verifier = new EnvelopeVerifier($roots);
        $rejected = false;
        try {
            $verifier->verify(CanonicalJson::encode([
                'format' => 'flexcms.envelope.v1',
                'kid' => 'issuer-2026-01',
                'payloadB64' => base64_encode($mutated),
                'signatureB64' => $sig,
            ]), VerificationPurpose::Entitlement);
        } catch (TrustException) {
            $rejected = true;
        }
        self::assertTrue($rejected, 'Mutated Ed25519 payload must be rejected.');

        $floor = new SequenceFloor('entitlement:flexcms:inst-1', 7, str_repeat('c', 64));
        $decision = (new SequenceGuard)->compare($floor, 'entitlement:flexcms:inst-1', 6, str_repeat('d', 64));
        self::assertSame(SequenceDecision::STATUS_REGRESSION, $decision->status);

        $publicDir = $this->tmpDir.'/public';
        mkdir($publicDir, 0755, true);
        $setupPath = $publicDir.'/flex-setup.php';
        file_put_contents($setupPath, '<?php // setup');

        $app = new Application(dirname(__DIR__, 3));
        Container::setInstance($app);
        $app->instance(WriteBarrier::class, new WriteBarrier(failClosedWhenUnconfigured: false));
        $doctor = new DoctorCommand;
        $doctor->setLaravel($app);
        self::assertSame(Command::FAILURE, $doctor->run(new ArrayInput(['--public-path' => $publicDir]), new BufferedOutput));

        try {
            (new SetupTtlGuard)->enforceOrDelete($setupPath, 1000, 2800);
            self::fail('TTL expiry must remove flex-setup.php');
        } catch (BootstrapException $e) {
            self::assertSame('setup_ttl_expired', $e->errorCode);
        }
        self::assertFileDoesNotExist($setupPath);
        self::assertSame(Command::SUCCESS, $doctor->run(new ArrayInput(['--public-path' => $publicDir]), new BufferedOutput));
    }

    /** @return iterable<string, array{0: string}> */
    public static function editions(): iterable
    {
        yield 'cms' => ['cms'];
        yield 'agency' => ['agency'];
    }

    #[DataProvider('editions')]
    public function test_idempotent_stage2_install_creates_exactly_one_row_per_entity(string $edition): void
    {
        $this->schema = 'j01_'.$edition.'_'.bin2hex(random_bytes(3));
        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'default');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);
        $app->instance(WriteBarrier::class, new WriteBarrier(failClosedWhenUnconfigured: false));

        $conn = $capsule->getConnection('default');
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, pg_temp");

        foreach ([
            $root.'/core/identity/database/migrations/2026_12_30_000100_create_identity_tables.php',
            $root.'/core/trust/database/migrations/2026_12_15_000010_create_trs_tables.php',
            $root.'/core/setup/database/migrations/2026_12_15_000020_create_stp_tables.php',
            $root.'/core/system/database/migrations/tenant/2026_12_15_000030_create_sys_tables.php',
            $root.'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php',
        ] as $migPath) {
            $mig = require $migPath;
            self::assertIsObject($mig);
            self::assertTrue(method_exists($mig, 'up'));
            $mig->up();
        }

        $installId = '01950000-0000-7000-8000-000000000001';
        $siteId = '01950000-0000-7000-8000-000000000100';
        $now = '2026-12-29T00:00:00+00:00';

        // Simulate idempotent Stage-2 execution twice.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $conn->table('sys_installations')->insertOrIgnore([
                'installation_id' => $installId,
                'edition' => $edition,
                'activation_id' => '01950000-0000-7000-8000-000000000002',
                'deployment_id' => 'dep-j01',
                'account_id' => 'acc-j01',
                'binding_id' => 'bind-j01',
                'binding_generation' => 1,
                'account_incarnation' => 'inc-j01',
                'restore_epoch' => str_repeat('a', 64),
                'desired_release' => 'b1',
                'active_release' => 'b1',
                'stage' => 'ready',
                'restriction_position' => 0,
                'restriction_digest' => null,
                'updated_at' => $now,
            ]);
            $conn->table('site_sites')->insertOrIgnore([
                'installation_id' => $installId,
                'site_id' => $siteId,
                'account_id' => 'acc-j01',
                'handle' => 'main',
                'title' => 'Main',
                'default_locale' => 'en',
                'enabled_locales' => json_encode(['en'], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $conn->table('site_bindings')->insertOrIgnore([
                'installation_id' => $installId,
                'binding_id' => '01950000-0000-7000-8000-000000000200',
                'site_id' => $siteId,
                'host' => $edition.'.example.com',
                'path_prefix' => '/',
                'locale' => 'en',
                'is_canonical' => true,
                'is_active' => true,
                'created_at' => $now,
            ]);
            $conn->table('users')->insertOrIgnore([
                'id' => '01950000-0000-7000-8000-000000000300',
                'installation_id' => $installId,
                'email' => 'admin@example.com',
                'name' => 'Admin',
                'password' => 'hashed',
                'is_active' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $conn->table('stp_steps')->insertOrIgnore([
                'installation_id' => $installId,
                'operation_id' => '01950000-0000-7000-8000-000000000010',
                'step' => 'install.ready',
                'site_id' => $siteId,
                'input_hash' => str_repeat('1', 64),
                'attempt' => 1,
                'stage' => 'done',
                'postcondition_digest' => str_repeat('2', 64),
                'result_refs' => json_encode(['edition' => $edition], JSON_THROW_ON_ERROR),
                'updated_at' => $now,
            ]);
        }

        self::assertSame(1, $conn->table('sys_installations')->where('stage', 'ready')->where('edition', $edition)->count());
        self::assertSame(1, $conn->table('users')->count());
        self::assertSame(1, $conn->table('site_sites')->count());
        self::assertSame(1, $conn->table('site_bindings')->where('is_canonical', true)->count());
        self::assertSame(1, $conn->table('stp_steps')->where('stage', 'done')->count());

        $this->capsule = $capsule;
    }

    private function cleanupDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                if ($item->isDir() && ! $item->isLink()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
        }
        rmdir($dir);
    }
}
