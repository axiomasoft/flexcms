<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Access\Contracts\AccessChecker;
use Flex\Extensions\Access;
use Flex\Extensions\ApplyPackage;
use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Data\PackageLease;
use Flex\Extensions\Data\PackagePurchase;
use Flex\Extensions\Enums\ActivationProfile;
use Flex\Extensions\Enums\ExtensionAbility;
use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\Filament\Purchases;
use Flex\Extensions\PackageStore;
use Flex\Extensions\PackageStoreOptions;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Extensions\ReadGrant;
use Flex\Extensions\RequestInstall;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\Models\StaffUser;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\TestEnvironment;

require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';

/**
 * End-to-end R-07 verification of `flex:extensions:run` on the assembled application
 * with real AccessChecker, AzGuard, StaffUser, ExecutionContextRunner, EnsureHandler,
 * GuardedModuleLifecycle (`mod_modules`), DatabaseScopeControl (`pg-control`), and PackageStore.
 */
final class AssembledExtensionWorkerTest extends AssembledAppTestCase
{
    private const string EPOCH = '1111111111111111111111111111111111111111111111111111111111111111';

    private string $tempDir = '';

    private string $storageDir = '';

    private string $trustFile = '';

    private string $topologyFile = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    private string $entitlementId = '';

    private ?PublisherKeyring $keys = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::ensureModuleRegistry();
    }

    protected function configureAssembledApplication(Repository $config): void
    {
        $this->tempDir = sys_get_temp_dir().'/flex-ext-worker-'.bin2hex(random_bytes(6));
        $this->storageDir = $this->tempDir.'/storage';
        $this->trustFile = $this->tempDir.'/trust.json';
        $this->topologyFile = $this->tempDir.'/topology.json';
        mkdir($this->storageDir, 0700, true);
        chmod($this->storageDir, 0700);

        $this->keys = PublisherKeyring::deterministicTestFixture();
        file_put_contents($this->trustFile, json_encode($this->keys->trustRoots()->toArray(), JSON_THROW_ON_ERROR));

        $config->set([
            'flex-extensions.storage' => $this->storageDir,
            'flex-extensions.trust' => $this->trustFile,
            'flex-extensions.catalog' => null,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_ext_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->entitlementId = (string) Str::uuid7();

        $ctrlDbConfig = TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', ['search_path' => $this->controlSchema] + $ctrlDbConfig);

        /** @var object{cluster: string, db: string} $appIdentity */
        $appIdentity = DB::connection('pgsql')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');
        /** @var object{cluster: string, db: string} $ctrlIdentity */
        $ctrlIdentity = DB::connection('control')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');

        file_put_contents($this->topologyFile, json_encode([
            'deployment' => $this->deploymentId,
            'installation' => $this->installationId,
            'appDatabase' => $appIdentity->db,
            'appCluster' => $appIdentity->cluster,
            'appRecovery' => 'app-recovery-1',
            'controlDatabase' => $ctrlIdentity->db,
            'controlCluster' => $ctrlIdentity->cluster,
            'controlRecovery' => 'control-recovery-1',
        ], JSON_THROW_ON_ERROR));
        chmod($this->topologyFile, 0600);

        $this->app['config']->set('flex.scope.deployment_id', $this->deploymentId);
        $this->app['config']->set('flex.scope.control_connection', 'control');
        $this->app['config']->set('flex-operations.schema.tenant.database', $appIdentity->db);
        $this->app['config']->set('flex-operations.schema.budget.database', $ctrlIdentity->db);
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $this->topologyFile);
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: self::EPOCH));

        // Prepare isolated control schema with scp_routes/scp_tickets.
        DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());

        // Migrate app-side tables required by extensions, installation marker, and Packman module lifecycle.
        foreach ([
            'core/extensions/database/migrations',
            'core/system/database/migrations/tenant',
            'core/foundation/database/migrations/tenant',
            'extra/vendors/packman/packages/modules/database/migrations/tenant',
        ] as $path) {
            self::assertSame(0, Artisan::call('migrate', [
                '--path' => $root.'/'.$path,
                '--realpath' => true,
                '--force' => true,
            ]), Artisan::output());
        }

        // Register open physical binding for the installation account used by ExecutionContext.
        $accountId = $this->installationId;
        $bindingId = (string) Str::uuid7();
        $accountIncarnation = (string) Str::uuid7();
        $this->app->make(DatabaseScopeControl::class)->register(
            $accountId,
            new PhysicalBinding(
                deploymentId: $this->deploymentId,
                bindingId: $bindingId,
                bindingGeneration: 1,
                accountIncarnation: $accountIncarnation,
                restoreEpoch: self::EPOCH,
                mode: 'open',
                controlRevision: 1,
            ),
        );

        DB::table('sys_installations')->insert([
            'installation_id' => $this->installationId,
            'edition' => 'cms',
            'activation_id' => (string) Str::uuid7(),
            'deployment_id' => $this->deploymentId,
            'account_id' => $accountId,
            'binding_id' => $bindingId,
            'binding_generation' => 1,
            'account_incarnation' => $accountIncarnation,
            'restore_epoch' => self::EPOCH,
            'desired_release' => 'r1',
            'active_release' => 'r1',
            'stage' => 'ready',
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->tempDir !== '') {
            (new Filesystem)->deleteDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_worker_takes_signed_package_from_requested_to_enabled_and_read_grant_allows_render(): void
    {
        $staff = $this->createStaffWithInstallGrant();
        [$digest, $ctx] = $this->seedSignedPackageAndRequest($staff, 'op-worker-enable-1');

        self::assertSame(0, Artisan::call('flex:extensions:run', [
            '--once' => true,
            '--installation' => $this->installationId,
            '--epoch' => self::EPOCH,
        ]), Artisan::output());

        $req = DB::table('ext_requests')->where('operation_key', 'op-worker-enable-1')->first();
        self::assertNotNull($req);
        self::assertSame('enabled', $req->stage);
        self::assertNull($req->lease_owner);

        self::assertSame('active', DB::table('ext_packages')->where('package_id', 'pickup.terms')->value('status'));
        $grant = DB::table('ext_scope_grants')->where('package_id', 'pickup.terms')->first();
        self::assertNotNull($grant);
        self::assertTrue((bool) $grant->enabled);
        self::assertSame(1, $grant->grant_version);

        $moduleState = DB::table('mod_modules')->where('name', HandlerPolicy::MODULE)->value('state');
        self::assertSame('enabled', $moduleState);

        $ref = ReadGrant::reference('pickup.terms', $digest, 1);
        $decision = $this->app->make(ExecutionContextRunner::class)->run(
            $ctx,
            new Purpose('extensions:render'),
            fn (ExecutionContext $activeCtx): array => $this->app->make(ReadGrant::class)->forRender($activeCtx, $ref, 1, $this->keyring()->trustRoots()),
        );
        self::assertSame([
            'allowed' => true,
            'fallback' => false,
            'grantVersion' => 1,
            'reason' => 'allowed',
        ], $decision);
    }

    public function test_panel_confirmation_is_bound_to_the_action_and_requester(): void
    {
        $staff = $this->createStaffWithInstallGrant();
        [, $ctx] = $this->seedSignedPackageAndRequest($staff, null);
        $this->actingAs($staff);
        $this->app->make(ExecutionContextRunner::class)->run($ctx, new Purpose('extensions:request'), function (): void {
            $purchases = $this->app->make(Purchases::class);
            $row = $purchases->rows()['pickup.terms'];
            self::assertSame('install', $row['action']);
            self::assertIsString($row['confirmation']);
            try {
                $purchases->submit(PackageAction::Disable, $row['confirmation']);
                self::fail('An install confirmation cannot authorize disabling.');
            } catch (ExtensionException $e) {
                self::assertSame('forbidden', $e->errorCode);
            }
            $purchases->submit(PackageAction::Install, $row['confirmation']);
            $purchases->submit(PackageAction::Install, $row['confirmation']);
            self::assertSame(1, DB::table('ext_requests')->count());
            $this->actingAs($this->createStaff());
            $this->expectException(ExtensionException::class);
            $purchases->submit(PackageAction::Install, $row['confirmation']);
        });
    }

    public function test_worker_refuses_purchase_for_a_different_host_profile(): void
    {
        $this->seedSignedPackageAndRequest($this->createStaffWithInstallGrant(), 'wrong-profile');
        DB::table('ext_purchases')->update(['profile' => 'store']);

        self::assertSame(1, Artisan::call('flex:extensions:run', ['--once' => true]));
        self::assertSame('package', DB::table('ext_requests')->value('error_code'));
        self::assertSame(0, DB::table('ext_scope_grants')->count());
    }

    public function test_worker_reads_installation_and_epoch_from_configured_installation(): void
    {
        $staff = $this->createStaffWithInstallGrant();
        $this->seedSignedPackageAndRequest($staff, 'op-worker-configured-1');

        self::assertSame(0, Artisan::call('flex:extensions:run', ['--once' => true]), Artisan::output());

        $req = DB::table('ext_requests')->where('operation_key', 'op-worker-configured-1')->first();
        self::assertNotNull($req);
        self::assertSame('enabled', $req->stage);
    }

    public function test_worker_rejects_when_requester_deactivated_after_request(): void
    {
        $staff = $this->createStaffWithInstallGrant();
        [$digest, $ctx] = $this->seedSignedPackageAndRequest($staff, 'op-worker-deactivated-1');

        $staff->forceFill(['is_active' => false])->save();

        self::assertSame(1, Artisan::call('flex:extensions:run', [
            '--once' => true,
            '--installation' => $this->installationId,
            '--epoch' => self::EPOCH,
        ]));

        $req = DB::table('ext_requests')->where('operation_key', 'op-worker-deactivated-1')->first();
        self::assertNotNull($req);
        self::assertSame('rejected', $req->stage);
        self::assertSame('forbidden', $req->error_code);
        self::assertSame(0, DB::table('ext_scope_grants')->count());

        $ref = ReadGrant::reference('pickup.terms', $digest, 1);
        $decision = $this->app->make(ExecutionContextRunner::class)->run(
            $ctx,
            new Purpose('extensions:render'),
            fn (ExecutionContext $activeCtx): array => $this->app->make(ReadGrant::class)->forRender($activeCtx, $ref, 1, $this->keyring()->trustRoots()),
        );
        self::assertFalse($decision['allowed']);
    }

    public function test_worker_rejects_when_grant_revoked_after_request(): void
    {
        $staff = $this->createStaffWithInstallGrant();
        $this->seedSignedPackageAndRequest($staff, 'op-worker-revoked-1');

        $this->app->make(AzGuard::class)
            ->panel('admin')
            ->for($staff)
            ->revokePermission('extensions.install', on: AssignmentScopeRef::of('site', $this->siteId));

        self::assertSame(1, Artisan::call('flex:extensions:run', [
            '--once' => true,
            '--installation' => $this->installationId,
            '--epoch' => self::EPOCH,
        ]));

        $req = DB::table('ext_requests')->where('operation_key', 'op-worker-revoked-1')->first();
        self::assertNotNull($req);
        self::assertSame('rejected', $req->stage);
        self::assertSame('forbidden', $req->error_code);
        self::assertSame(0, DB::table('ext_scope_grants')->count());
    }

    public function test_worker_rejects_claim_without_subject_id(): void
    {
        $staff = $this->createStaffWithInstallGrant();
        $this->seedSignedPackageAndRequest($staff, 'op-worker-nosubject-1');

        DB::table('ext_requests')
            ->where('operation_key', 'op-worker-nosubject-1')
            ->update(['subject_id' => null]);

        self::assertSame(1, Artisan::call('flex:extensions:run', [
            '--once' => true,
            '--installation' => $this->installationId,
            '--epoch' => self::EPOCH,
        ]));

        $req = DB::table('ext_requests')->where('operation_key', 'op-worker-nosubject-1')->first();
        self::assertNotNull($req);
        self::assertSame('rejected', $req->stage);
        self::assertSame('forbidden', $req->error_code);
        self::assertSame(0, DB::table('ext_scope_grants')->count());
    }

    public function test_worker_refuses_to_run_without_installation_identity(): void
    {
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation(''));

        self::assertSame(1, Artisan::call('flex:extensions:run', ['--once' => true]));
        self::assertStringContainsString('missing_installation_or_epoch', Artisan::output());
    }

    public function test_lost_lease_does_not_write_grant_or_mark_rejected(): void
    {
        $staff = $this->createStaffWithInstallGrant();
        [, $ctx] = $this->seedSignedPackageAndRequest($staff, 'op-worker-leaselost-1');

        $claim = $this->app->make(ClaimRequest::class)->next($this->installationId, self::EPOCH);
        self::assertInstanceOf(PackageLease::class, $claim);

        // Simulate another worker stealing the lease before ApplyPackage runs.
        DB::table('ext_requests')
            ->where('operation_key', 'op-worker-leaselost-1')
            ->update([
                'lease_no' => $claim->number + 1,
                'lease_owner' => (string) Str::uuid7(),
            ]);

        $runner = $this->app->make(ExecutionContextRunner::class);
        $workAuth = $this->app->make(WorkAuthentication::class);
        $apply = $this->app->make(ApplyPackage::class);

        try {
            $runner->run($ctx, new Purpose('extensions:apply'), static function (ExecutionContext $activeCtx) use ($apply, $claim, $staff, $workAuth): void {
                $workAuth->run($staff, static function () use ($apply, $claim, $activeCtx, $staff): void {
                    $apply->handle($claim, $activeCtx, $staff);
                });
            });
            self::fail('Expected ExtensionException(lease_lost).');
        } catch (ExtensionException $e) {
            self::assertSame('lease_lost', $e->errorCode);
        }

        $req = DB::table('ext_requests')->where('operation_key', 'op-worker-leaselost-1')->first();
        self::assertNotNull($req);
        self::assertSame('claimed', $req->stage);
        self::assertSame(0, DB::table('ext_scope_grants')->count());
    }

    public function test_package_store_works_with_cached_config_and_cleared_environment(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $catalogDir = $this->tempDir.'/catalog';
        mkdir($catalogDir, 0700, true);
        chmod($catalogDir, 0700);
        $configCache = $this->tempDir.'/config.php';

        $keyring = $this->keyring();
        $bytes = $keyring->signEnvelope('block_data', [
            'format' => 'block-data.v1',
            'kid' => $keyring->keyForRole('block_data')['kid'],
            'publisher' => 'issuer-test',
            'packageId' => 'pickup.terms',
            'version' => '1.0.0',
            'renderer' => 'notice.v1',
            'hostContract' => 'extension.v1',
            'allowedProfiles' => ['cms', 'store'],
            'fields' => [['key' => 'caption', 'type' => 'plainText', 'required' => true, 'maxLength' => 80]],
            'values' => ['caption' => 'Cached config delivery'],
            'fallback' => 'pickup-info-link',
            'permissions' => [],
        ]);
        $digest = hash('sha256', $bytes);
        file_put_contents($catalogDir.'/'.$digest.'.json', $bytes);
        chmod($catalogDir.'/'.$digest.'.json', 0600);

        $cacheProc = new Process(
            [PHP_BINARY, $repoRoot.'/artisan', 'config:cache'],
            $repoRoot,
            [
                'APP_ENV' => 'testing',
                'APP_CONFIG_CACHE' => $configCache,
                'FLEXCMS_EXTENSION_STORAGE' => $this->storageDir,
                'FLEXCMS_EXTENSION_CATALOG' => $catalogDir,
                'FLEXCMS_EXTENSION_TRUST' => $this->trustFile,
            ],
        );
        $cacheProc->mustRun();
        self::assertFileExists($configCache);

        $probeScript = <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! $app->configurationIsCached()) {
    fwrite(STDERR, "config is not cached\n");
    exit(2);
}
$purchase = new Flex\Extensions\Data\PackagePurchase('pickup.terms', '1.0.0', 'issuer-test', $argv[2], '01950000-0000-7000-8000-000000000500', 'cms');
$data = $app->make(Flex\Extensions\PackageStore::class)->read($purchase, fetch: true);
echo json_encode($data, JSON_THROW_ON_ERROR);
PHP;
        $probeFile = $this->tempDir.'/probe-cached.php';
        file_put_contents($probeFile, $probeScript);

        $probeProc = new Process(
            [PHP_BINARY, $probeFile, $repoRoot, $digest],
            $repoRoot,
            [
                'APP_ENV' => 'testing',
                'APP_CONFIG_CACHE' => $configCache,
                'FLEXCMS_EXTENSION_STORAGE' => false,
                'FLEXCMS_EXTENSION_CATALOG' => false,
                'FLEXCMS_EXTENSION_TRUST' => false,
            ],
        );
        $probeProc->mustRun();

        /** @var array{packageId?: string, values?: array{caption?: string}} $data */
        $data = json_decode($probeProc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('pickup.terms', $data['packageId'] ?? null);
        self::assertSame('Cached config delivery', $data['values']['caption'] ?? null);
        self::assertFileExists($this->storageDir.'/'.$digest.'.json');
    }

    public function test_package_store_enforces_storage_and_catalog_path_and_permission_checks(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $digest = str_repeat('a', 64);
        $purchase = new PackagePurchase('pickup.terms', '1.0.0', 'issuer-test', $digest, $this->entitlementId, 'cms');

        // 1. World-readable storage directory (0755) must be rejected.
        $insecureDir = $this->tempDir.'/insecure-storage';
        mkdir($insecureDir, 0755, true);
        chmod($insecureDir, 0755);
        $insecureStore = new PackageStore(
            new PackageStoreOptions(storageRoot: $insecureDir, trustFile: $this->trustFile),
            $repoRoot,
            ActivationProfile::Cms,
        );
        try {
            $insecureStore->read($purchase);
            self::fail('Expected 0755 storage directory to be rejected.');
        } catch (ExtensionException $e) {
            self::assertSame('storage', $e->errorCode);
        }

        // 2. Storage inside app base_path() must be rejected.
        $insideDir = $repoRoot.'/storage/ext-test-'.bin2hex(random_bytes(4));
        mkdir($insideDir, 0700, true);
        chmod($insideDir, 0700);
        try {
            $insideStore = new PackageStore(
                new PackageStoreOptions(storageRoot: $insideDir, trustFile: $this->trustFile),
                $repoRoot,
                ActivationProfile::Cms,
            );
            try {
                $insideStore->read($purchase);
                self::fail('Expected storage directory inside base_path() to be rejected.');
            } catch (ExtensionException $e) {
                self::assertSame('storage', $e->errorCode);
            }
        } finally {
            rmdir($insideDir);
        }

        // 3. Missing catalogRoot with fetch: true must throw offline (503).
        $offlineStore = new PackageStore(
            new PackageStoreOptions(storageRoot: $this->storageDir, catalogRoot: null, trustFile: $this->trustFile),
            $repoRoot,
            ActivationProfile::Cms,
        );
        try {
            $offlineStore->read($purchase, fetch: true);
            self::fail('Expected missing catalogRoot to throw offline.');
        } catch (ExtensionException $e) {
            self::assertSame('offline', $e->errorCode);
            self::assertSame(503, $e->httpStatus);
        }
    }

    public function test_access_check_performs_single_lookup_without_sit_node_fallback(): void
    {
        $grantedStaff = $this->createStaffWithInstallGrant();
        $ungrantedStaff = $this->createStaff();
        $ctx = new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->installationId, 'site', $this->siteId),
            locale: 'ru',
            channel: 'http',
            restoreEpoch: self::EPOCH,
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        );

        // Real assembled AzGuard allows granted staff and denies ungranted staff.
        self::assertSame($grantedStaff->principalId(), $this->app->make(Access::class)->check($ctx, $grantedStaff, ExtensionAbility::Install));
        try {
            $this->app->make(Access::class)->check($ctx, $ungrantedStaff, ExtensionAbility::Install);
            self::fail('Expected ungranted staff to be denied.');
        } catch (ExtensionException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }

        // Verify strictly one AccessChecker::allowed() call (no legacy or unnormalized fallback).
        $spy = new class implements AccessChecker
        {
            /** @var list<array{entityKey: string, action: string}> */
            public array $calls = [];

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                $this->calls[] = ['entityKey' => $entityKey, 'action' => $action];

                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $this->app->instance(AccessChecker::class, $spy);

        try {
            $this->app->make(Access::class)->check($ctx, $ungrantedStaff, ExtensionAbility::Install);
            self::fail('Expected spy AccessChecker denial.');
        } catch (ExtensionException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }

        self::assertSame(
            [['entityKey' => 'ext.extension', 'action' => 'extensions.install']],
            $spy->calls,
        );
    }

    private function createStaffWithInstallGrant(): StaffUser
    {
        $this->enterSite($this->siteId);
        $staff = $this->createStaff();
        $this->app->make(AzGuard::class)
            ->panel('admin')
            ->for($staff)
            ->grantPermission('extensions.install', on: AssignmentScopeRef::of('site', $this->siteId));

        return $staff;
    }

    /** @return array{0: string, 1: ExecutionContext} */
    private function seedSignedPackageAndRequest(StaffUser $staff, ?string $operationKey): array
    {
        $keyring = $this->keyring();
        $bytes = $keyring->signEnvelope('block_data', [
            'format' => 'block-data.v1',
            'kid' => $keyring->keyForRole('block_data')['kid'],
            'publisher' => 'issuer-test',
            'packageId' => 'pickup.terms',
            'version' => '1.0.0',
            'renderer' => 'notice.v1',
            'hostContract' => 'extension.v1',
            'allowedProfiles' => ['cms', 'store'],
            'fields' => [['key' => 'caption', 'type' => 'plainText', 'required' => true, 'maxLength' => 80]],
            'values' => ['caption' => 'Покажите номер заказа при выдаче'],
            'fallback' => 'pickup-info-link',
            'permissions' => [],
        ]);
        $digest = hash('sha256', $bytes);
        file_put_contents($this->storageDir.'/'.$digest.'.json', $bytes);
        chmod($this->storageDir.'/'.$digest.'.json', 0600);

        DB::table('ext_purchases')->updateOrInsert(
            ['installation_id' => $this->installationId, 'package_id' => 'pickup.terms'],
            [
                'entitlement_id' => $this->entitlementId,
                'receipt_digest' => $digest,
                'status' => 'active',
                'site_id' => $this->siteId,
                'publisher' => 'issuer-test',
                'version' => '1.0.0',
                'profile' => 'cms',
                'expires_at' => null,
                'revoked_at' => null,
            ],
        );

        $ctx = new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->installationId, 'site', $this->siteId),
            locale: 'ru',
            channel: 'cli',
            restoreEpoch: self::EPOCH,
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        );

        if ($operationKey === null) {
            return [$digest, $ctx];
        }

        $this->app->make(ExecutionContextRunner::class)->run($ctx, new Purpose('extensions:request'), function (ExecutionContext $activeCtx) use ($staff, $digest, $operationKey): void {
            $this->app->make(RequestInstall::class)->handle($activeCtx, $staff, [
                'action' => 'install',
                'operation' => $operationKey,
                'package' => 'pickup.terms',
                'purchase' => $this->entitlementId,
                'version' => '1.0.0',
                'digest' => $digest,
                'expected' => 0,
                'release' => 'r1',
            ]);
        });

        return [$digest, $ctx];
    }

    private function keyring(): PublisherKeyring
    {
        return $this->keys ?? throw new \LogicException('Keyring not initialized.');
    }
}
