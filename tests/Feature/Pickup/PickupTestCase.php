<?php

declare(strict_types=1);

namespace Tests\Feature\Pickup;

use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Delivery\Schema\ApplySchema;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaPlan;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use RuntimeException;
use Studio\Pickup\PickupModule;
use Studio\Pickup\Schema\PickupSchemaSets;
use Studio\Pickup\Schema\StudioSchemaManifest;

require_once dirname(__DIR__, 3).'/packages/studio-pickup/src/autoload.php';
if (is_file(getcwd().'/packages/delivery/src/Schema/autoload.php')) {
    require_once getcwd().'/packages/delivery/src/Schema/autoload.php';
} else {
    require_once dirname(__DIR__, 3).'/packages/delivery/src/Schema/autoload.php';
}

abstract class PickupTestCase extends TestCase
{
    protected const string INSTALL = '00000000-0000-7000-8000-000000000001';
    protected const string ACCOUNT = '00000000-0000-7000-8000-000000000002';
    protected const string EDITOR = '00000000-0000-7000-8000-000000000003';
    protected const string ADMIN = '00000000-0000-7000-8000-000000000004';
    protected const string OTHER = '00000000-0000-7000-8000-000000000005';
    protected const string SITE_A = '00000000-0000-7000-8000-000000000006';
    protected const string SITE_B = '00000000-0000-7000-8000-000000000007';

    protected string $repoRoot;
    protected string $profile;
    protected string $topology = '';
    protected string $workDir = '';
    protected string $workMarker = '';
    protected SiteScope $siteA;
    protected SiteScope $siteB;
    protected SiteUser $editorA;
    protected SiteUser $editorB;
    protected DisposableDatabaseGuard $guard;
    /** @var array<string, mixed> */
    protected array $schemaMap = [];
    protected StudioSchemaManifest $studioManifest;
    /** @var list<Application> */
    protected array $extraBootedAppInstances = [];
    /** @var array<string, array<string, mixed>> */
    private static array $schemaMapCache = [];

    public function createApplication(): Application
    {
        $repoRoot = dirname(__DIR__, 3);
        $manifest = StudioSchemaManifest::load($repoRoot);
        $providerClass = $manifest->providerClass();

        /** @var Application $app */
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->booting(static function () use ($app, $providerClass): void {
            $app->register($providerClass);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->extraBootedAppInstances = [];
        $this->repoRoot = dirname(__DIR__, 3);
        $this->profile = (string) (getenv('PROFILE') ?: 'cms');
        $this->guard = DisposableDatabaseGuard::fromEnvironment();
        $this->studioManifest = StudioSchemaManifest::load($this->repoRoot);

        $builtMap = getcwd().'/profiles/schema-map.json';
        $mapPath = is_file($builtMap) ? $builtMap : $this->repoRoot.'/profiles/schema-map.json';
        if (! isset(self::$schemaMapCache[$mapPath])) {
            self::$schemaMapCache[$mapPath] = json_decode((string) file_get_contents($mapPath), true, flags: JSON_THROW_ON_ERROR);
        }
        $this->schemaMap = self::$schemaMapCache[$mapPath];

        $this->workDir = sys_get_temp_dir().'/t07-work-'.bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
        $this->workMarker = bin2hex(random_bytes(16));
        file_put_contents($this->workDir.'/.t07-disposable', $this->workMarker);

        $this->bootstrapCoreAndStudioSchema(studioVersion: $this->initialStudioVersion());
        $this->provisionSites();
    }

    protected function initialStudioVersion(): int
    {
        return 2;
    }

    protected function tearDown(): void
    {
        if ($this->topology !== '' && is_file($this->topology)) {
            @unlink($this->topology);
            putenv('SITES_TOPOLOGY');
        }
        if ($this->workDir !== '' && is_dir($this->workDir)) {
            $this->disposeWorkDir($this->workDir, $this->workMarker);
        }
        foreach ($this->extraBootedAppInstances as $extraApp) {
            if ($extraApp->bound('db')) {
                $extraApp->make('db')->disconnect();
            }
            $extraApp->flush();
            restore_error_handler();
            restore_exception_handler();
        }
        $this->extraBootedAppInstances = [];
        $this->schemaMap = [];
        if ($this->app !== null) {
            $this->activateApp($this->app);
        }
        parent::tearDown();
        gc_collect_cycles();
    }

    protected function activateApp(Application $app): void
    {
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();
        if ($app->bound('db')) {
            Model::setConnectionResolver($app->make('db'));
        }
        if ($app->bound('events')) {
            Model::setEventDispatcher($app->make('events'));
        }
    }

    /**
     * Explicit disposable-directory guard (throws 403 unless explicit marker token matches).
     */
    protected function disposeWorkDir(string $dir, string $token): void
    {
        $real = realpath($dir);
        $markerFile = $dir.'/.t07-disposable';
        if ($real === false || $real !== $dir || ! is_file($markerFile) || ! hash_equals($token, (string) file_get_contents($markerFile))) {
            throw new RuntimeException('disposable work directory marker required', 403);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($real);
    }

    /**
     * Resets control + app databases and applies core profile sets + pinned Studio Pickup v1 or v2.
     */
    protected function bootstrapCoreAndStudioSchema(int $studioVersion = 2): void
    {
        foreach (['control' => 'DB_CONTROL_DATABASE', 'pgsql' => 'DB_DATABASE'] as $conn => $env) {
            $dbName = (string) getenv($env);
            $this->guard->resetPublicSchema(DB::connection($conn), $dbName);
            DB::purge($conn);
            $kernel = app(Kernel::class);
            $code = $kernel->call('flexcms:schema', [
                '--mode' => 'apply',
                '--connection' => $conn,
                '--database' => $dbName,
                '--profile' => $this->profile,
            ]);
            self::assertSame(0, $code, $kernel->output());
        }

        if ($studioVersion === 1) {
            $v1App = $this->bootIsolatedSchemaApp([
                new PickupSchemaSets($this->studioManifest->migrationsPath(1), 1),
            ]);
            $this->applyStudioSetOnConnection(
                app: $v1App,
                connection: 'pgsql',
                database: (string) getenv('DB_DATABASE'),
                studioVersion: 1,
                includeCoreSets: false,
            );
            DB::purge('pgsql');
        } elseif ($studioVersion === 2) {
            $this->applyStudioSetOnConnection(
                app: $this->app,
                connection: 'pgsql',
                database: (string) getenv('DB_DATABASE'),
                studioVersion: 2,
                includeCoreSets: false,
            );
        }
    }

    protected function provisionSites(): void
    {
        if ($this->topology !== '' && is_file($this->topology)) {
            @unlink($this->topology);
        }
        $this->topology = (string) tempnam(sys_get_temp_dir(), 't07-sites-');
        putenv('SITES_TOPOLOGY='.$this->topology);
        $channels = [];
        if ($this->profile === 'store') {
            foreach ([self::SITE_A, self::SITE_B] as $site) {
                $channels[$site] = ['storeId' => $site, 'sellerId' => self::ACCOUNT, 'channel' => 'web'];
            }
        }
        file_put_contents($this->topology, json_encode([
            'deployment' => 't07',
            'installation' => self::INSTALL,
            'appCluster' => (string) getenv('T07_APP_CLUSTER'),
            'controlCluster' => (string) getenv('T07_CONTROL_CLUSTER'),
            'appDatabase' => (string) getenv('DB_DATABASE'),
            'controlDatabase' => (string) getenv('DB_CONTROL_DATABASE'),
            'appRecovery' => 'app-volume',
            'controlRecovery' => 'control-volume',
            'channels' => $channels,
        ], JSON_THROW_ON_ERROR));

        $binding = new PhysicalBinding('t07', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        DB::table('dlv_installations')->insert([
            'installation_id' => self::INSTALL,
            'activation_id' => self::INSTALL,
            'account_id' => self::ACCOUNT,
            'profile' => $this->profile,
            'deployment_id' => 't07',
            'binding_id' => 'primary',
            'binding_generation' => 1,
            'account_incarnation' => 'first',
            'restore_epoch' => $binding->restoreEpoch,
            'stage' => 'installing',
            'desired_release' => 'b1',
            'active_release' => 'b1',
        ]);
        app(DatabaseScopeControl::class)->register(self::ACCOUNT, $binding);

        VerifiedInstall::run(function ($install): void {
            $receipt = app(CreateFirstSite::class)->handle($install, new SiteSeed(self::SITE_A, 'a.test'));
            app(CreateFirstAdmin::class)->handle($install, new FirstAdminInput($receipt->key, 'admin', 'admin-pass'));
        });
        DB::table('dlv_installations')->update(['stage' => 'ready']);
        DB::purge('pgsql');

        DB::transaction(function (): void {
            DB::table('sit_sites')->insert([
                'installation_id' => self::INSTALL,
                'site_id' => self::SITE_B,
                'account_id' => self::ACCOUNT,
                'locale' => 'en',
                'canonical_domain' => 'b.test',
                'active' => true,
            ]);
            DB::table('sit_domains')->insert([
                'installation_id' => self::INSTALL,
                'site_id' => self::SITE_B,
                'host' => 'b.test',
            ]);
        });

        foreach ([
            ['site' => self::SITE_A, 'subject' => self::EDITOR, 'pass' => 'cred-a'],
            ['site' => self::SITE_B, 'subject' => self::OTHER, 'pass' => 'cred-b'],
        ] as $u) {
            DB::table('sit_users')->insert([
                'installation_id' => self::INSTALL,
                'site_id' => $u['site'],
                'subject_id' => $u['subject'],
                'login_key' => 'editor',
                'password_hash' => bcrypt($u['pass'], ['rounds' => 4]),
            ]);
        }

        $this->siteB = $this->resolveSite('b');
        $this->siteA = $this->resolveSite('a');
        $this->editorA = app(SiteUserProvider::class)->member($this->siteA, self::EDITOR, 1);
        $this->editorB = app(SiteUserProvider::class)->member($this->siteB, self::OTHER, 1);
        auth()->guard()->setUser($this->editorA);
    }

    protected function resolveSite(string $host): SiteScope
    {
        $request = Request::create('https://'.$host.'.test/');
        app()->instance('request', $request);

        return app(ResolveSite::class)->handle(SiteInput::http($request));
    }

    protected function asStaffA(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->editorA);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), $work);
    }

    protected function asStaffB(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->editorB);

        return app(SiteExecution::class)->run($this->siteB, Viewer::authenticated($this->siteB), $work);
    }

    protected function asGuestA(\Closure $work): mixed
    {
        auth()->guard()->forgetUser();

        return app(PublicExecution::class)->run($this->siteA, Viewer::guest(), PublicAction::Read, $work);
    }

    /**
     * Boots a fresh isolated Laravel Application with custom SchemaSetProvider(s) for real T02 Plan/Apply/Compare tests.
     *
     * @param  list<SchemaSetProvider>  $extraProviders
     */
    protected function bootIsolatedSchemaApp(array $extraProviders = []): Application
    {
        $prevContainer = Container::getInstance();
        try {
            /** @var Application $app */
            $app = require getcwd().'/bootstrap/app.php';
            $app->booting(static function () use ($app, $extraProviders): void {
                foreach ($extraProviders as $idx => $provider) {
                    $key = 't07.extra_schema_provider.'.$idx;
                    $app->instance($key, $provider);
                    $app->tag([$key], SchemaSetProvider::class);
                }
            });
            $app->make(Kernel::class)->bootstrap();
            $this->extraBootedAppInstances[] = $app;

            $appHost = (string) (getenv('DB_HOST') ?: 't07r2-pg-app');
            $pg = static fn (string $db): array => [
                'driver' => 'pgsql',
                'host' => $appHost,
                'port' => '5432',
                'database' => $db,
                'username' => (string) (getenv('DB_USERNAME') ?: 'postgres'),
                'password' => (string) (getenv('DB_PASSWORD') ?: 'postgres'),
                'charset' => 'utf8',
                'prefix' => '',
                'prefix_indexes' => true,
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ];

            $cfg = $app->make(ConfigRepository::class);
            $v1v2Db = (string) (getenv('T07_DB_V1V2') ?: "t07_v1v2_{$this->profile}");
            $v2CleanDb = (string) (getenv('T07_DB_V2CLEAN') ?: "t07_v2clean_{$this->profile}");
            $cfg->set('database.connections.t07_v1v2', $pg($v1v2Db));
            $cfg->set('database.connections.t07_v2clean', $pg($v2CleanDb));

            return $app;
        } finally {
            if ($prevContainer instanceof Application) {
                $this->activateApp($prevContainer);
            }
        }
    }

    /**
     * Applies Studio Pickup (and optionally core profile sets) through the real T02 PlanSchema + ApplySchema pipeline
     * using ONLY the pinned `packages/studio-pickup/schema-map.json` manifest (ZERO runtime file hashing, ZERO scratch DB).
     *
     * @return array{plan: SchemaPlan, report: \FlexCMS\Delivery\Schema\SchemaReport, snapshot: SchemaCatalogSnapshot}
     */
    protected function applyStudioSetOnConnection(
        Application $app,
        string $connection,
        string $database,
        int $studioVersion,
        bool $includeCoreSets = true,
        ?SchemaCatalogSnapshot $previousCatalog = null,
        ?string $trustedStudioRoot = null,
    ): array {
        $profileSpec = $this->schemaMap['profiles'][$this->profile];
        $coreAllowed = array_values($profileSpec['connections']['app']['allowedSetIds']);
        $allowed = [...$coreAllowed, $this->studioManifest->setId()];

        $trustedRoots = $this->buildTrustedRoots($app, $trustedStudioRoot ?? $this->studioManifest->trustedRoot());
        $ownerPrefixes = $profileSpec['ownerPrefixes'];
        $packagePrefixes = $profileSpec['packageTablePrefixes'];
        $expectedSets = $this->studioManifest->buildExpectedSets($this->schemaMap, $this->profile, $studioVersion);
        $expectedCatalog = $this->studioManifest->buildExpectedCatalog(
            $this->schemaMap,
            $this->profile,
            $studioVersion,
            $connection,
            $database,
        );

        /** @var DatabaseManager $dbm */
        $dbm = $app->make(DatabaseManager::class);
        /** @var SchemaMigrator $migrator */
        $migrator = $app->make(SchemaMigrator::class);
        /** @var SchemaSets $sets */
        $sets = $app->make(SchemaSets::class);
        $compare = new CompareSchema($dbm, $migrator);

        $intermediateCatalogs = [];
        foreach ($profileSpec['connections']['app']['intermediateCatalogs'] as $prefixKey => $digest) {
            $baseline = $this->schemaMap['catalogBaselines'][$digest] ?? null;
            if (is_array($baseline)) {
                $intermediateCatalogs[$prefixKey] = SchemaCatalogSnapshot::fromNormalizedArray($baseline, $connection, $database);
            }
        }

        $effectivePrevious = $previousCatalog;
        if (! $includeCoreSets && $effectivePrevious === null) {
            $effectivePrevious = $compare->captureSnapshot($connection, 'public');
        }

        $finalPolicy = new SchemaPolicy(
            releaseId: 't07-'.$this->profile.'-v'.$studioVersion,
            profile: $this->profile,
            expectedDatabase: $database,
            allowedSetIds: $allowed,
            trustedRoots: $trustedRoots,
            ownerPrefixes: $ownerPrefixes,
            packageTablePrefixes: $packagePrefixes,
            expectedCatalog: $expectedCatalog,
            previousCatalog: $effectivePrevious,
            enforceCompatibleExpansionOnly: true,
            expectedSets: $expectedSets,
            intermediateCatalogs: $intermediateCatalogs,
        );

        $finalPlanner = new PlanSchema(
            sets: $sets,
            config: $app->make(ConfigRepository::class),
            migrator: $app->make('migrator'),
            policy: $finalPolicy,
            moduleBoundaryAvailable: $app->bound(ModuleMigrationBoundary::class),
        );

        $prevContainer = Container::getInstance();
        $this->activateApp($app);
        try {
            $fullPlan = $finalPlanner->handle($allowed, $connection);
            $applier = new ApplySchema($dbm, $migrator, $compare);
            $report = $applier->handle($fullPlan);
        } finally {
            if ($prevContainer instanceof Application) {
                $this->activateApp($prevContainer);
            }
        }

        return [
            'plan' => $fullPlan,
            'report' => $report,
            'snapshot' => $report->diff->snapshot,
        ];
    }

    /** @return array<string, string> */
    protected function buildTrustedRoots(Application $app, string $studioRoot): array
    {
        $vendor = $app->basePath('vendor');
        $roots = [
            'axiomasoft/azguard' => $vendor.'/axiomasoft/azguard',
            'axiomasoft/vaulter-core' => $vendor.'/axiomasoft/vaulter-core',
            'axiomasoft/vaulter-media' => $vendor.'/axiomasoft/vaulter-media',
            'axiomasoft/packman-modules' => $vendor.'/axiomasoft/packman-modules',
            'axiomasoft/packman-panels' => $vendor.'/axiomasoft/packman-panels',
            'axiomasoft/corex' => $vendor.'/axiomasoft/corex',
            'axiomasoft/corex-access' => $vendor.'/axiomasoft/corex-access',
            'axiomasoft/corex-media' => $vendor.'/axiomasoft/corex-media',
            'flexcms/delivery' => $app->basePath('packages/delivery'),
            'flexcms/sites' => $app->basePath('packages/sites'),
            PickupModule::PACKAGE => $studioRoot,
        ];
        if ($this->profile === 'store') {
            foreach (['commerz', 'commerz-catalog', 'commerz-inventory', 'commerz-pricing', 'commerz-sales', 'commerz-shipping'] as $pkg) {
                $roots['axiomasoft/'.$pkg] = $vendor.'/axiomasoft/'.$pkg;
            }
            $roots['flexcms/storefront'] = $app->basePath('packages/storefront');
        }

        return $roots;
    }

    /**
     * Reads `control.corex_scope_tickets` on a fresh PG connection and asserts ZERO
     * outstanding / unknown / conflicting tickets remain.
     *
     * @return list<string>
     */
    protected function assertCleanScopeTickets(): array
    {
        $pending = DB::connection('control')->table('corex_scope_tickets')
            ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])
            ->get(['kind', 'state'])
            ->all();
        self::assertSame([], $pending, 'Expected zero outstanding/unknown/conflicting tickets in control.corex_scope_tickets');

        return DB::connection('control')->table('corex_scope_tickets')
            ->where('kind', 'local-write')
            ->orderBy('ticket_id')
            ->pluck('state')
            ->all();
    }

    /**
     * Verifies full T03 `close -> drain -> reopen` lifecycle on control + app DBs using fresh PG backend PIDs.
     */
    protected function assertEpochCloseDrainReopen(): void
    {
        $control = app(DatabaseScopeControl::class);
        $ticketsBefore = $this->assertCleanScopeTickets();

        $initialPid = (int) DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::purge('control');
        $writerPid = (int) DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($initialPid, $writerPid);

        $current = $this->resolveSite('a')->physical;
        $closing = $control->close(self::ACCOUNT, $current->controlRevision);
        $drained = $control->drain(self::ACCOUNT, $closing);
        self::assertSame([$current->controlRevision + 1, $current->controlRevision + 2], [$closing, $drained]);

        $nextBinding = new PhysicalBinding('t07', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        $appWriterPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertSame(
            1,
            DB::table('dlv_installations')
                ->where('restore_epoch', $current->restoreEpoch)
                ->update(['restore_epoch' => $nextBinding->restoreEpoch]),
        );
        DB::purge('pgsql');
        $appReaderPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($appWriterPid, $appReaderPid);

        $verify = static function (PhysicalBinding $next): bool {
            app(PhysicalBindingVerifier::class)->verify($next, app(TenantContextResolver::class)->current(), DB::connection());

            return true;
        };

        try {
            $control->reopen(self::ACCOUNT, $drained, $current, $verify);
            self::fail('Expected ScopeContextMismatch when reopening with stale binding fence');
        } catch (ScopeContextMismatch $e) {
            self::assertSame('A verified new binding fence is required.', $e->getMessage());
        }

        $opened = $control->reopen(self::ACCOUNT, $drained, $nextBinding, $verify);
        DB::purge('control');
        $readerPid = (int) DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writerPid, $readerPid);

        self::assertSame($ticketsBefore, $this->assertCleanScopeTickets());
        $reopened = $this->resolveSite('a')->physical;
        self::assertSame([$opened, 'open', $nextBinding->restoreEpoch], [$reopened->controlRevision, $reopened->mode, $reopened->restoreEpoch]);

        $this->siteA = $this->resolveSite('a');
        $this->siteB = $this->resolveSite('b');
        $this->editorA = app(SiteUserProvider::class)->member($this->siteA, self::EDITOR, 1);
        $this->editorB = app(SiteUserProvider::class)->member($this->siteB, self::OTHER, 1);
    }

    /**
     * Reads a point row from a fresh independent PG connection (verifying distinct backend PID).
     *
     * @return ?array<string, mixed>
     */
    protected function readPointInFreshConnection(SiteScope $scope, string $pointId): ?array
    {
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::purge('t07_observer');
        config(['database.connections.t07_observer' => config('database.connections.pgsql')]);
        $obs = DB::connection('t07_observer');
        try {
            $obsPid = (int) $obs->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $obsPid, 'Observer must use an independent PostgreSQL backend PID');

            $row = $obs->table('cst_pickup_points')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->siteId)
                ->where('locale', $scope->locale)
                ->where('id', $pointId)
                ->first();

            return $row !== null ? (array) $row : null;
        } finally {
            DB::purge('t07_observer');
        }
    }

    /**
     * Reads a provenance state row from `cst_pickup_district_state` on a fresh PG connection.
     *
     * @return ?array<string, mixed>
     */
    protected function readDistrictStateInFreshConnection(SiteScope $scope, string $pointId): ?array
    {
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::purge('t07_observer');
        config(['database.connections.t07_observer' => config('database.connections.pgsql')]);
        $obs = DB::connection('t07_observer');
        try {
            $obsPid = (int) $obs->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $obsPid);

            $row = $obs->table('cst_pickup_district_state')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->siteId)
                ->where('locale', $scope->locale)
                ->where('point_id', $pointId)
                ->first();

            return $row !== null ? (array) $row : null;
        } finally {
            DB::purge('t07_observer');
        }
    }

    /**
     * Executes a callback on an independent PG connection (different PID) to simulate an independent N-1 or N writer.
     *
     * @template T
     * @param  \Closure(Connection, int): T  $fn
     * @return T
     */
    protected function runOnIndependentConnection(\Closure $fn): mixed
    {
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::purge('t07_peer');
        config(['database.connections.t07_peer' => config('database.connections.pgsql')]);
        $peer = DB::connection('t07_peer');
        try {
            $peerPid = (int) $peer->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $peerPid, 'Peer writer must use an independent PostgreSQL backend PID');

            return $fn($peer, $peerPid);
        } finally {
            DB::purge('t07_peer');
        }
    }

    /**
     * Bulk-inserts $count v1 rows (`p000001`..`p100000`) on PG17 using ONLY v1 columns (NEVER referencing `district`).
     * When $assertV1Schema is true, explicitly asserts `district` column does NOT yet exist in information_schema.
     */
    protected function seedBulkPointsPg(
        SiteScope $scope,
        string $cityId,
        int $count = 100000,
        ?Connection $db = null,
        bool $assertV1Schema = false,
    ): void {
        $conn = $db ?? DB::connection('pgsql');

        if ($assertV1Schema) {
            $hasDistrict = $conn->selectOne(
                "SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'cst_pickup_points' AND column_name = 'district'",
                [],
                false,
            );
            self::assertNull($hasDistrict, 'v1 schema must NOT have cst_pickup_points.district column before DDL upgrade');
        }

        $conn->statement(
            "INSERT INTO cst_cities (installation_id, site_id, id, locale, title, version)
             VALUES (?, ?, ?, ?, ?, 1)
             ON CONFLICT DO NOTHING",
            [$scope->installationId, $scope->siteId, $cityId, $scope->locale, 'Новосибирск'],
        );

        $conn->statement(
            "INSERT INTO cst_pickup_points
                (installation_id, site_id, id, locale, version, title, address, city_id, hours_text, provider, point_code)
             SELECT
                ?::uuid,
                ?::uuid,
                'p' || lpad(g::text, 6, '0'),
                ?,
                1,
                'Пункт #' || g::text,
                CASE
                    WHEN g = ? THEN 'Спорный перекрёсток, 99999'
                    WHEN g = ? THEN 'Неизвестный проезд, 100000'
                    WHEN (g % 2) = 1 THEN 'Северная ул., д. ' || g::text
                    ELSE 'Южная ул., д. ' || g::text
                END,
                ?,
                CASE WHEN (g % 1000) = 0 THEN 'по договорённости' ELSE '09:00-21:00' END,
                NULL,
                NULL
             FROM generate_series(1, ?) AS g",
            [
                $scope->installationId,
                $scope->siteId,
                $scope->locale,
                $count - 1,
                $count,
                $cityId,
                $count,
            ],
        );
    }

    /**
     * Populates a separate clean v2 database with the exact canonical final P4 dataset (100,001 rows)
     * for cross-database digest and projection parity comparison against upgraded v1->v2.
     */
    protected function seedCleanV2FinalDatasetPg(Connection $conn, SiteScope $scope, string $cityId, int $count = 100000): void
    {
        $conn->statement(
            "INSERT INTO cst_cities (installation_id, site_id, id, locale, title, version)
             VALUES (?, ?, ?, ?, ?, 1)
             ON CONFLICT DO NOTHING",
            [$scope->installationId, $scope->siteId, $cityId, $scope->locale, 'Новосибирск'],
        );

        // Behind-cursor row p000000 + bulk rows p000001..p100000 with final resolved/manual districts
        $conn->statement(
            "INSERT INTO cst_pickup_points
                (installation_id, site_id, id, locale, version, title, address, city_id, hours_text, provider, point_code, district)
             VALUES (?, ?, 'p000000', ?, 2, 'Вставка N-1 левее курсора', 'Северная ул., д. 0', ?, NULL, NULL, NULL, 'Северный')",
            [$scope->installationId, $scope->siteId, $scope->locale, $cityId],
        );

        $conn->statement(
            "INSERT INTO cst_pickup_points
                (installation_id, site_id, id, locale, version, title, address, city_id, hours_text, provider, point_code, district)
             SELECT
                ?::uuid,
                ?::uuid,
                'p' || lpad(g::text, 6, '0'),
                ?,
                2,
                'Пункт #' || g::text,
                CASE
                    WHEN g = ? THEN 'Спорный перекрёсток, 99999'
                    WHEN g = ? THEN 'Неизвестный проезд, 100000'
                    WHEN (g % 2) = 1 THEN 'Северная ул., д. ' || g::text
                    ELSE 'Южная ул., д. ' || g::text
                END,
                ?,
                CASE WHEN (g % 1000) = 0 THEN 'по договорённости' ELSE '09:00-21:00' END,
                NULL,
                NULL,
                CASE
                    WHEN g = 60005 THEN 'Восточный (ручной)'
                    WHEN g = ? THEN 'Центральный'
                    WHEN g = ? THEN 'Западный'
                    WHEN (g % 2) = 1 THEN 'Северный'
                    ELSE 'Южный'
                END
             FROM generate_series(1, ?) AS g",
            [
                $scope->installationId,
                $scope->siteId,
                $scope->locale,
                $count - 1,
                $count,
                $cityId,
                $count - 1,
                $count,
                $count,
            ],
        );
    }
}
