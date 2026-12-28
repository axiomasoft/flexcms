<?php

declare(strict_types=1);

namespace Tests\Feature\Schema;

use FlexCMS\Delivery\Schema\ApplySchema;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\DeliverySchemaServiceProvider;
use FlexCMS\Delivery\Schema\DeliverySchemaSets;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\SchemaDriftException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaLockTimeoutException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaDiff;
use FlexCMS\Delivery\Schema\SchemaExecutionHooks;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use FlexCMS\Release\LocalAutoload;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Internal\Migration\TaggedSchemaSets;
use Packman\Schema\SchemaMigrationGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

if (! class_exists(PlanSchema::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}

final class SchemaReplayTest extends TestCase
{
    private const string STUDIO_PACKAGE = 'studio/pickup';

    private const string STUDIO_SET_ID = 'studio/pickup:tenant';

    private string $profile;

    private string $repoRoot;

    private string $fixturesDir;

    private string $mapPath;

    /** @var array<string, mixed> */
    private array $schemaMap;

    private DisposableDatabaseGuard $guard;

    private int $bootedApps = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootedApps = 0;
        $this->profile = (string) (getenv('PROFILE') ?: 'cms');
        $this->repoRoot = dirname(__DIR__, 3);
        $this->fixturesDir = __DIR__.'/Fixtures';
        $builtMap = getcwd().'/profiles/schema-map.json';
        $this->mapPath = is_file($builtMap) ? $builtMap : $this->repoRoot.'/profiles/schema-map.json';
        self::assertFileExists($this->mapPath);
        $this->schemaMap = json_decode((string) file_get_contents($this->mapPath), true, flags: JSON_THROW_ON_ERROR);
        $this->guard = DisposableDatabaseGuard::fromEnvironment();
    }

    protected function tearDown(): void
    {
        while ($this->bootedApps > 0) {
            restore_error_handler();
            restore_exception_handler();
            $this->bootedApps--;
        }
        parent::tearDown();
    }

    /**
     * Boots a fresh isolated Laravel Application from the built profile without any test-only Delivery registration.
     *
     * @param  list<SchemaSetProvider>  $extraProviders
     */
    private function bootFreshApp(array $extraProviders = []): Application
    {
        /** @var Application $app */
        $app = require getcwd().'/bootstrap/app.php';
        $app->booting(static function () use ($app, $extraProviders): void {
            foreach ($extraProviders as $idx => $provider) {
                $key = 't02.extra_schema_provider.'.$idx;
                $app->instance($key, $provider);
                $app->tag([$key], SchemaSetProvider::class);
            }
        });
        $app->make(Kernel::class)->bootstrap();
        $this->bootedApps++;

        // T02-R1-08: DeliverySchemaServiceProvider must be auto-registered by host ProfileServiceProvider before SchemaSets.
        self::assertNotNull(
            $app->getProvider(DeliverySchemaServiceProvider::class),
            'DeliverySchemaServiceProvider must be registered automatically by host boot without test bootstrap.',
        );

        $appAHost = (string) (getenv('T02_PG_APP_A_HOST') ?: 't02-pg-app-a');
        $appBHost = (string) (getenv('T02_PG_APP_B_HOST') ?: 't02-pg-app-b');
        $controlHost = (string) (getenv('T02_PG_CONTROL_HOST') ?: 't02-pg-control');

        $appADb = (string) (getenv('T02_DB_APP_A') ?: ($this->profile === 'store' ? 't02_app_store' : 't02_app_a'));
        $replayAppDb = (string) (getenv('T02_DB_REPLAY_APP') ?: ($this->profile === 'store' ? 't02_replay_store' : 't02_replay_app'));
        $appBDb = (string) (getenv('T02_DB_APP_B') ?: 't02_app_b');
        $controlDb = (string) (getenv('T02_DB_CONTROL') ?: 't02_control');
        $replayControlDb = (string) (getenv('T02_DB_REPLAY_CONTROL') ?: 't02_replay_control');

        $pg = static fn (string $host, string $db): array => [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => '5432',
            'database' => $db,
            'username' => 'postgres',
            'password' => 'postgres',
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];

        $config = $app['config'];
        $config->set('database.default', 'app_a');
        $config->set('database.connections.pgsql', $pg($appAHost, $appADb));
        $config->set('database.connections.app_a', $pg($appAHost, $appADb));
        $config->set('database.connections.replay_app', $pg($appAHost, $replayAppDb));
        $config->set('database.connections.app_b', $pg($appBHost, $appBDb));
        $config->set('database.connections.control', $pg($controlHost, $controlDb));
        $config->set('database.connections.replay_control', $pg($controlHost, $replayControlDb));
        $config->set('database.connections.app_v1v2', $pg($appAHost, 't02_app_v1v2'));
        $config->set('database.connections.app_v2clean', $pg($appAHost, 't02_app_v2clean'));

        return $app;
    }

    private function dbName(Application $app, string $connection): string
    {
        return (string) $app['config']->get("database.connections.{$connection}.database");
    }

    private function resetDisposable(Application $app, string $connection): void
    {
        $expected = $this->dbName($app, $connection);
        $conn = $app->make('db')->connection($connection);
        $this->guard->resetPublicSchema($conn, $expected);
        $app->make('db')->purge($connection);
    }

    /** @param list<SchemaSet> $sets */
    private function providerOf(array $sets): SchemaSetProvider
    {
        return new class($sets) implements SchemaSetProvider
        {
            /** @param list<SchemaSet> $sets */
            public function __construct(private readonly array $sets) {}

            public function sets(): array
            {
                return $this->sets;
            }
        };
    }

    /** @return array<string, mixed> */
    private function profileSpec(): array
    {
        return $this->schemaMap['profiles'][$this->profile];
    }

    /** @return list<string> */
    private function appAllowedSets(): array
    {
        return $this->profileSpec()['connections']['app']['allowedSetIds'];
    }

    /** @return array<string, string> */
    private function appHashes(): array
    {
        return $this->profileSpec()['connections']['app']['migrationHashes'];
    }

    /** @return array<string, string> */
    private function ownerPrefixes(): array
    {
        return $this->profileSpec()['ownerPrefixes'];
    }

    /** @return array<string, list<string>> */
    private function packageTablePrefixes(): array
    {
        return $this->profileSpec()['packageTablePrefixes'];
    }

    /** @return array<string, array<string, mixed>> */
    private function expectedSets(): array
    {
        return $this->profileSpec()['sets'];
    }

    /** @return array<string, string> */
    private function trustedRootsForApp(Application $app): array
    {
        $basePath = $app->basePath();
        $roots = ['flexcms/delivery' => $basePath.'/packages/delivery'];
        foreach ($this->expectedSets() as $setSpec) {
            $pkg = (string) $setSpec['package'];
            if (in_array($pkg, ['flexcms/sites', 'flexcms/storefront'], true)) {
                $roots[$pkg] = $basePath.'/packages/'.basename($pkg);
            } elseif ($pkg !== 'flexcms/delivery') {
                $roots[$pkg] = $basePath.'/vendor/'.$pkg;
            }
        }

        return $roots;
    }

    /** @return array<string, mixed> */
    private function resolveCatalogEntry(mixed $entry): array
    {
        if (is_string($entry)) {
            return $this->schemaMap['catalogBaselines'][$entry];
        }

        return $entry;
    }

    private function mapExpectedCatalog(string $connKey, string $connection, string $database): SchemaCatalogSnapshot
    {
        $raw = $this->resolveCatalogEntry($this->profileSpec()['connections'][$connKey]['expectedCatalog']);

        return SchemaCatalogSnapshot::fromNormalizedArray($raw, $connection, $database, 'public');
    }

    /** @return array<string, SchemaCatalogSnapshot> */
    private function mapIntermediateCatalogs(string $connKey, string $connection, string $database): array
    {
        $out = [];
        foreach ($this->profileSpec()['connections'][$connKey]['intermediateCatalogs'] ?? [] as $k => $raw) {
            $out[$k] = SchemaCatalogSnapshot::fromNormalizedArray($this->resolveCatalogEntry($raw), $connection, $database, 'public');
        }

        return $out;
    }

    private function buildProfilePolicy(
        Application $app,
        string $releaseId,
        string $connKey,
        string $connection,
        ?int $lockTimeoutMs = null,
    ): SchemaPolicy {
        $dbName = $this->dbName($app, $connection);
        $connSpec = $this->profileSpec()['connections'][$connKey];

        return new SchemaPolicy(
            releaseId: $releaseId,
            profile: $this->profile,
            expectedDatabase: $dbName,
            allowedSetIds: $connSpec['allowedSetIds'],
            trustedRoots: $this->trustedRootsForApp($app),
            ownerPrefixes: $this->ownerPrefixes(),
            frozenMigrationHashes: $connSpec['migrationHashes'],
            packageTablePrefixes: $this->packageTablePrefixes(),
            expectedCatalog: $this->mapExpectedCatalog($connKey, $connection, $dbName),
            lockTimeoutMs: $lockTimeoutMs ?? 10000,
            expectedSets: $this->expectedSets(),
            intermediateCatalogs: $this->mapIntermediateCatalogs($connKey, $connection, $dbName),
        );
    }

    private function prefixKeyOf(SchemaCatalogSnapshot $snap): string
    {
        $names = $snap->appliedMigrationNames();
        sort($names, SORT_STRING);

        return hash('sha256', json_encode($names, JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $extraTables */
    private function cloneSnapshotWithExtraRelations(SchemaCatalogSnapshot $base, array $extraTables): SchemaCatalogSnapshot
    {
        $arr = $base->normalizedStructure();
        foreach ($extraTables as $tbl) {
            $arr['relations'][$tbl] = [
                'nspname' => $base->schema,
                'relkind' => 'r',
                'role_name' => 'postgres',
                'relpersistence' => 'p',
                'relrowsecurity' => false,
                'relforcerowsecurity' => false,
                'relacl' => '{}',
            ];
        }
        ksort($arr['relations'], SORT_STRING);

        return SchemaCatalogSnapshot::fromNormalizedArray($arr, $base->connection, $base->database, $base->schema);
    }

    /**
     * Captures a clean PG17 baseline snapshot for test-only fixture subsets (not present in production schema-map.json).
     *
     * @param  list<SchemaSetProvider>  $extraProviders
     * @param  list<list<string>>  $orderedGroupSetIds
     */
    private function captureCleanFixtureBaseline(array $extraProviders, array $orderedGroupSetIds): SchemaCatalogSnapshot
    {
        $cleanApp = $this->bootFreshApp($extraProviders);
        $cleanApp['config']->set('database.default', 'replay_app');
        $this->resetDisposable($cleanApp, 'replay_app');
        $migrator = $cleanApp->make(SchemaMigrator::class);
        foreach ($orderedGroupSetIds as $groupSets) {
            $migrator->migrateSets($groupSets, 'replay_app');
        }
        $snap = (new CompareSchema($cleanApp->make('db'), $migrator))->captureSnapshot('replay_app', 'public');
        $this->resetDisposable($cleanApp, 'replay_app');

        return $snap;
    }

    /**
     * Executes standalone `php artisan flexcms:schema` from the built profile root with zero test bootstrap.
     *
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function runArtisanSchema(array $args, array $env = []): Process
    {
        $appAHost = (string) (getenv('T02_PG_APP_A_HOST') ?: 't02-pg-app-a');
        $controlHost = (string) (getenv('T02_PG_CONTROL_HOST') ?: 't02-pg-control');
        $appADb = (string) (getenv('T02_DB_APP_A') ?: ($this->profile === 'store' ? 't02_app_store' : 't02_app_a'));
        $controlDb = (string) (getenv('T02_DB_CONTROL') ?: 't02_control');

        $baseEnv = [
            'APP_ENV' => 'testing',
            'PROFILE' => $this->profile,
            'PROFILE_PLAN_SHA256' => (string) getenv('PROFILE_PLAN_SHA256'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $appAHost,
            'DB_PORT' => '5432',
            'DB_DATABASE' => $appADb,
            'DB_USERNAME' => 'postgres',
            'DB_PASSWORD' => 'postgres',
            'DB_CONTROL_HOST' => $controlHost,
            'DB_CONTROL_PORT' => '5432',
            'DB_CONTROL_DATABASE' => $controlDb,
            'DB_CONTROL_USERNAME' => 'postgres',
            'DB_CONTROL_PASSWORD' => 'postgres',
        ];

        $process = new Process([PHP_BINARY, getcwd().'/artisan', 'flexcms:schema', ...$args], getcwd(), $env + $baseEnv);
        $process->run();

        return $process;
    }

    public function test_disposable_database_guard_blocks_unsafe_reset_without_touching_state(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'app_a');
        $db = $app->make('db')->connection('app_a');
        $actualDb = $this->dbName($app, 'app_a');

        $db->statement('CREATE TABLE t02_guard_sentinel (id int PRIMARY KEY, note text NOT NULL)');
        $db->table('t02_guard_sentinel')->insert(['id' => 1, 'note' => 'must_survive']);

        // Negative injection 1: wrong APP_ENV
        $badEnvGuard = new DisposableDatabaseGuard('production', 't02_', [$actualDb]);
        try {
            $badEnvGuard->resetPublicSchema($db, $actualDb);
            self::fail('Expected UnsafeDatabaseResetException for production APP_ENV.');
        } catch (UnsafeDatabaseResetException $e) {
            self::assertSame('disposable_guard_env', $e->errorCode);
        }

        // Negative injection 2: missing disposable marker prefix
        $noMarkerGuard = new DisposableDatabaseGuard('testing', '', [$actualDb]);
        try {
            $noMarkerGuard->resetPublicSchema($db, $actualDb);
            self::fail('Expected UnsafeDatabaseResetException for empty marker.');
        } catch (UnsafeDatabaseResetException $e) {
            self::assertSame('disposable_guard_marker', $e->errorCode);
        }

        // Negative injection 3: current_database() mismatch against expected/allowlist
        $wrongDbGuard = new DisposableDatabaseGuard('testing', 't02_', ['t02_other_db']);
        try {
            $wrongDbGuard->resetPublicSchema($db, 't02_other_db');
            self::fail('Expected UnsafeDatabaseResetException for mismatched current_database().');
        } catch (UnsafeDatabaseResetException $e) {
            self::assertSame('disposable_guard_database', $e->errorCode);
        }

        // Verify sentinel table and row are 100% untouched after all three rejected attempts.
        $row = $db->table('t02_guard_sentinel')->where('id', 1)->first();
        self::assertNotNull($row);
        self::assertSame('must_survive', $row->note);

        // Positive: valid guard resets cleanly.
        $this->guard->resetPublicSchema($db, $actualDb);
        $tables = $db->select("SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relkind='r'");
        self::assertSame([], $tables);
    }

    public function test_auto_load_disabled_on_host_boot_and_rejected_by_negative_fixture(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'app_a');
        $comparer = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));

        self::assertFalse(SchemaMigrationGuard::shouldAutoLoad($app));
        self::assertSame([], $app->make('migrator')->paths());

        // Negative fixture 1: explicit auto_load_migrations = true config (T02v2-R1-03: verify PG catalog & journal unchanged)
        /** @var array<string, mixed> $badFixture */
        $badFixture = require $this->fixturesDir.'/negative/auto-load-config.php';
        $badConfig = new ConfigRepository($badFixture);
        self::assertTrue(SchemaMigrationGuard::isEnabled($badConfig));

        $before1 = $comparer->captureSnapshot('app_a');
        $policy = $this->buildProfilePolicy($app, 't02-neg-autoload', 'app', 'app_a');
        $planner = new PlanSchema($app->make(SchemaSets::class), $badConfig, $app->make('migrator'), $policy);
        try {
            $planner->handle($this->appAllowedSets(), 'app_a');
            self::fail('Expected SchemaPlanException(auto_load_enabled).');
        } catch (SchemaPlanException $e) {
            self::assertSame('auto_load_enabled', $e->errorCode);
        }
        $after1 = $comparer->captureSnapshot('app_a');
        self::assertSame($before1->catalogDigest, $after1->catalogDigest);
        self::assertSame($before1->journal, $after1->journal);

        // Negative fixture 2: a provider secretly registered a path into Laravel Migrator even when config=false
        $before2 = $comparer->captureSnapshot('app_a');
        $migrator = $app->make('migrator');
        $migrator->path($this->fixturesDir.'/studio-pickup-v1');
        $planner2 = new PlanSchema($app->make(SchemaSets::class), $app['config'], $migrator, $policy);
        try {
            $planner2->handle($this->appAllowedSets(), 'app_a');
            self::fail('Expected SchemaPlanException(auto_load_paths_present).');
        } catch (SchemaPlanException $e) {
            self::assertSame('auto_load_paths_present', $e->errorCode);
        }
        $after2 = $comparer->captureSnapshot('app_a');
        self::assertSame($before2->catalogDigest, $after2->catalogDigest);
        self::assertSame($before2->journal, $after2->journal);
    }

    public function test_plan_schema_validates_graph_realpath_hashes_prefixes_and_med_files_sample(): void
    {
        $app = $this->bootFreshApp();
        $allowed = $this->appAllowedSets();
        $policy = $this->buildProfilePolicy($app, 't02-plan-check', 'app', 'app_a');
        $planner = new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $policy);
        $plan1 = $planner->handle($allowed, 'app_a');
        $plan2 = $planner->handle(array_reverse($allowed), 'app_a');

        self::assertSame($plan1->planDigest, $plan2->planDigest);
        self::assertSame([], $plan1->compatibilityIssues);

        // T02-R1-03: verify full physical table coverage in the prepared profile.
        $expectedTableCount = $this->profile === 'store' ? 136 : 44;
        self::assertCount($expectedTableCount, $plan1->tableOwners);
        self::assertArrayHasKey('sys_settings', $plan1->tableOwners);
        self::assertArrayHasKey('sys_audit_log', $plan1->tableOwners);
        self::assertArrayHasKey('v_outbox', $plan1->tableOwners);
        self::assertArrayHasKey('azg_permissions', $plan1->tableOwners);

        // Verify med_files physical name control sample (no implicit pmn_ prefix)
        $medFiles = array_values(array_filter(
            $plan1->migrations,
            static fn (array $m): bool => $m['migration'] === '2026_10_01_100010_create_med_files',
        ));
        self::assertCount(1, $medFiles);
        self::assertTrue($medFiles[0]['hasTablesFalse']);
        self::assertSame(['med_files'], $medFiles[0]['tables']);
        self::assertSame('axiomasoft/corex-media', $medFiles[0]['owner']);

        // T02v2-R1-02: Verify all 3 add_lookup_indexes migrations expose all 9 physical indexes in both PlanSchema and schema-map.json
        $expectedLookupIndexes = [
            '2026_10_01_010995_add_lookup_indexes' => [
                ['name' => 'sys_department_user_user_id_ix', 'table' => 'sys_department_user', 'owner' => 'axiomasoft/corex'],
                ['name' => 'sys_departments_parent_id_ix', 'table' => 'sys_departments', 'owner' => 'axiomasoft/corex'],
                ['name' => 'sys_departments_head_user_id_ix', 'table' => 'sys_departments', 'owner' => 'axiomasoft/corex'],
                ['name' => 'sys_departments_workspace_id_ix', 'table' => 'sys_departments', 'owner' => 'axiomasoft/corex'],
            ],
            '2026_10_01_030995_add_lookup_indexes' => [
                ['name' => 'aut_role_assignments_granted_by_ix', 'table' => 'aut_role_assignments', 'owner' => 'axiomasoft/corex-access'],
                ['name' => 'aut_role_assignments_workspace_id_ix', 'table' => 'aut_role_assignments', 'owner' => 'axiomasoft/corex-access'],
                ['name' => 'aut_roles_cloned_from_id_ix', 'table' => 'aut_roles', 'owner' => 'axiomasoft/corex-access'],
            ],
            '2026_10_01_100995_add_lookup_indexes' => [
                ['name' => 'med_conversions_file_ix', 'table' => 'med_conversions', 'owner' => 'axiomasoft/corex-media'],
                ['name' => 'med_operations_file_kind_ix', 'table' => 'med_operations', 'owner' => 'axiomasoft/corex-media'],
            ],
        ];
        $planMigsByName = [];
        foreach ($plan1->migrations as $m) {
            $planMigsByName[$m['migration']] = $m;
        }
        $mapMigsByName = [];
        foreach ($this->expectedSets() as $setSpec) {
            foreach ($setSpec['migrations'] ?? [] as $m) {
                if (is_array($m) && isset($m['migration'])) {
                    $mapMigsByName[$m['migration']] = $m;
                }
            }
        }
        foreach ($expectedLookupIndexes as $migName => $expectedIdxs) {
            self::assertArrayHasKey($migName, $planMigsByName);
            self::assertSame($expectedIdxs, $planMigsByName[$migName]['indexes']);
            self::assertArrayHasKey($migName, $mapMigsByName);
            self::assertSame($expectedIdxs, $mapMigsByName[$migName]['indexes'] ?? []);
            foreach ($expectedIdxs as $idxSpec) {
                self::assertArrayHasKey($idxSpec['name'], $plan1->indexOwners);
                self::assertSame($planMigsByName[$migName]['setId'], $plan1->indexOwners[$idxSpec['name']]);
            }
        }

        // Verify profile isolation: CMS has zero commerz sets; neither profile has tenant-cloud
        $setIdsInPlan = array_values(array_unique(array_column($plan1->migrations, 'setId')));
        self::assertNotContains('axiomasoft/corex-access:tenant-cloud', $setIdsInPlan);
        if ($this->profile !== 'store') {
            foreach ($setIdsInPlan as $sid) {
                self::assertStringNotContainsString('commerz', $sid);
            }
        } else {
            self::assertContains('axiomasoft/commerz-sales:commerz-sales', $setIdsInPlan);
            foreach (['str_cart_access', 'str_catalog_links', 'str_catalog_requests'] as $table) {
                self::assertSame('flexcms/storefront:tenant', $plan1->tableOwners[$table]);
            }
        }

        // Verify group ordering: Central Platform -> Tenant Platform -> Tenant Module
        $groupOrder = array_map(static fn (array $g): string => $g['scope'].':'.$g['lifecycle'], $plan1->groups);
        self::assertSame(['central:platform', 'tenant:platform', 'tenant:module'], $groupOrder);
    }

    public function test_plan_schema_negative_boundary_injections_leave_database_unchanged(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'app_a');
        $db = $app->make('db')->connection('app_a');
        $appADb = $this->dbName($app, 'app_a');
        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
        $beforeDigest = $compare->captureSnapshot('app_a')->catalogDigest;

        // 1. Cross-scope duplicate migration filename (Central vs Tenant sharing one `migrations` table!)
        $dupSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('test/dup-a', 'central', SchemaScope::Central, $this->fixturesDir.'/negative/duplicate-central', 1),
                new SchemaSet('test/dup-b', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/duplicate-tenant', 1),
            ]),
        ]);
        $this->assertPlanFails(
            $dupSets,
            $app,
            new SchemaPolicy('neg-dup', $this->profile, $appADb, ['test/dup-a:central', 'test/dup-b:tenant']),
            ['test/dup-a:central', 'test/dup-b:tenant'],
            'duplicate_migration_name',
        );

        // 2. Prefix conflict: two owners claiming `cst`
        $this->assertPlanFails(
            $app->make(SchemaSets::class),
            $app,
            new SchemaPolicy('neg-pfx', $this->profile, $appADb, ['flexcms/delivery:tenant'], ownerPrefixes: [
                'studio/pickup' => 'cst',
                'studio/other' => 'cst',
            ]),
            ['flexcms/delivery:tenant'],
            'prefix_conflict',
        );

        // 3. Foreign prefix: studio/rogue creating `med_hijack` owned by axiomasoft/corex-media
        $foreignPfxSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('studio/rogue', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/foreign-prefix', 1),
            ]),
        ]);
        $this->assertPlanFails(
            $foreignPfxSets,
            $app,
            new SchemaPolicy('neg-fpfx', $this->profile, $appADb, ['studio/rogue:tenant'], ownerPrefixes: [
                'axiomasoft/corex-media' => 'med',
                'studio/rogue' => 'rgx',
            ]),
            ['studio/rogue:tenant'],
            'foreign_prefix',
        );

        // 4. Disallowed set / unknown owner
        $this->assertPlanFails(
            $app->make(SchemaSets::class),
            $app,
            new SchemaPolicy('neg-disallowed', $this->profile, $appADb, ['flexcms/delivery:tenant']),
            ['axiomasoft/corex-access:tenant-cloud'],
            'disallowed_set',
        );

        // 5. Missing prerequisite
        $missingPreSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('studio/pickup', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/studio-pickup-v1', 1, prerequisiteSets: ['missing/pkg:tenant']),
            ]),
        ]);
        $this->assertPlanFails(
            $missingPreSets,
            $app,
            new SchemaPolicy('neg-prereq', $this->profile, $appADb, ['studio/pickup:tenant', 'missing/pkg:tenant']),
            ['studio/pickup:tenant'],
            'missing_prerequisite',
        );

        // 6. Prerequisite cycle
        $cycleSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('test/a', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/studio-pickup-v1', 1, prerequisiteSets: ['test/b:tenant']),
                new SchemaSet('test/b', 'tenant', SchemaScope::Tenant, $this->repoRoot.'/packages/delivery/database/migrations/tenant', 1, prerequisiteSets: ['test/a:tenant']),
            ]),
        ]);
        $this->assertPlanFails(
            $cycleSets,
            $app,
            new SchemaPolicy('neg-cycle', $this->profile, $appADb, ['test/a:tenant', 'test/b:tenant']),
            ['test/a:tenant'],
            'prerequisite_cycle',
        );

        // 7. Platform depending on Module
        $platOnModSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('test/mod', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/studio-pickup-v1', 1, lifecycle: SchemaLifecycle::Module),
                new SchemaSet('test/plat', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/duplicate-central', 1, lifecycle: SchemaLifecycle::Platform, prerequisiteSets: ['test/mod:tenant']),
            ]),
        ]);
        $this->assertPlanFails(
            $platOnModSets,
            $app,
            new SchemaPolicy('neg-pm', $this->profile, $appADb, ['test/plat:tenant', 'test/mod:tenant']),
            ['test/plat:tenant'],
            'platform_depends_on_module',
        );

        // 8. Tampered SHA-256 of frozen applied migration
        $tamperedHashes = $this->appHashes();
        $tamperedHashes['2026_12_15_000020_create_dlv_tables'] = str_repeat('0', 64);
        $this->assertPlanFails(
            $app->make(SchemaSets::class),
            $app,
            new SchemaPolicy('neg-hash', $this->profile, $appADb, ['flexcms/delivery:tenant'], frozenMigrationHashes: $tamperedHashes),
            ['flexcms/delivery:tenant'],
            'migration_hash_mismatch',
        );

        // 9. Untrusted root / path escape
        $this->assertPlanFails(
            $app->make(SchemaSets::class),
            $app,
            new SchemaPolicy('neg-root', $this->profile, $appADb, ['flexcms/delivery:tenant'], trustedRoots: [
                'flexcms/delivery' => $this->fixturesDir.'/negative',
            ]),
            ['flexcms/delivery:tenant'],
            'untrusted_path',
        );

        // 10. CREATE INDEX CONCURRENTLY forbidden
        $concSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('studio/pickup', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/concurrent-index', 1),
            ]),
        ]);
        $this->assertPlanFails(
            $concSets,
            $app,
            new SchemaPolicy('neg-conc', $this->profile, $appADb, ['studio/pickup:tenant']),
            ['studio/pickup:tenant'],
            'concurrent_index_forbidden',
        );

        // 11. Unsupported index type (USING hash)
        $hashIdxSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('studio/pickup', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/unsupported-index', 1),
            ]),
        ]);
        $this->assertPlanFails(
            $hashIdxSets,
            $app,
            new SchemaPolicy('neg-idx', $this->profile, $appADb, ['studio/pickup:tenant']),
            ['studio/pickup:tenant'],
            'unsupported_index_type',
        );

        // 12. Incompatible NOT NULL column without default in expansion phase
        $notNullSets = new TaggedSchemaSets([
            $this->providerOf([
                new SchemaSet('studio/pickup', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/incompatible-not-null', 1),
            ]),
        ]);
        $this->assertPlanFails(
            $notNullSets,
            $app,
            new SchemaPolicy('neg-nn', $this->profile, $appADb, ['studio/pickup:tenant'], enforceCompatibleExpansionOnly: true),
            ['studio/pickup:tenant'],
            'incompatible_schema_change',
        );

        // 13. Premature SchemaMigrator singleton resolution without ModuleMigrationBoundary
        $this->assertPlanFails(
            $app->make(SchemaSets::class),
            $app,
            new SchemaPolicy('neg-boundary', $this->profile, $appADb, ['axiomasoft/packman-modules:tenant', 'axiomasoft/corex-media:tenant']),
            ['axiomasoft/corex-media:tenant'],
            'boundary_order_error',
            moduleBoundaryAvailable: false,
        );

        // Confirm database state remained 100% unchanged after all 13 rejected boundary injections!
        self::assertSame($beforeDigest, $compare->captureSnapshot('app_a')->catalogDigest);
        self::assertSame([], $db->select("SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relkind='r'"));
    }

    public function test_control_and_app_isolated_apply_replay_and_idempotent_repeat(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'control');
        $this->resetDisposable($app, 'replay_control');
        $this->resetDisposable($app, 'app_a');
        $this->resetDisposable($app, 'replay_app');

        $dbManager = $app->make('db');
        $migrator = $app->make(SchemaMigrator::class);
        $compare = new CompareSchema($dbManager, $migrator);
        $apply = new ApplySchema($dbManager, $migrator, $compare);

        // Verify control and app_a live on truly independent PG17 clusters (different system_identifier).
        $controlSysId = (string) $dbManager->connection('control')->selectOne('SELECT system_identifier::text AS id FROM pg_control_system()')->id;
        $appSysId = (string) $dbManager->connection('app_a')->selectOne('SELECT system_identifier::text AS id FROM pg_control_system()')->id;
        self::assertNotSame($controlSysId, $appSysId, 'control and app must be independent PostgreSQL clusters');

        // 1. Apply control Dedicated set on control cluster using schema-map expectedCatalog!
        $controlPolicy = $this->buildProfilePolicy($app, 't02-control', 'control', 'control');
        $controlPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $controlPolicy))
            ->handle([DeliverySchemaSets::CONTROL_SET_ID], 'control');

        $preControlDiff = $compare->handle($controlPlan);
        self::assertSame(SchemaDiff::STATE_BEFORE_CLEAN, $preControlDiff->state);

        $controlReport = $apply->handle($controlPlan);
        self::assertSame(['2026_12_15_000010_install_corex_scope_control'], $controlReport->applied);
        self::assertTrue($controlReport->diff->matches);
        self::assertNotNull($controlReport->diff->expectedDigest);
        self::assertSame($controlReport->diff->expectedDigest, $controlReport->diff->actualDigest);
        self::assertArrayHasKey('snapshot', $controlReport->diff->toArray());
        self::assertSame(
            ['corex_provider_observations', 'corex_scope_routes', 'corex_scope_tickets'],
            $controlReport->diff->snapshot->schemaTables(),
        );
        // Verify single PID and single xact for control DDL + journal, and independent post-commit verify PID (T02v2-R1-01)
        $ctrlTrace = $controlReport->groupTraces[0];
        self::assertSame($ctrlTrace['pidBefore'], $ctrlTrace['pidDdl']);
        self::assertSame($ctrlTrace['pidBefore'], $ctrlTrace['pidJournal']);
        self::assertSame($ctrlTrace['xactBefore'], $ctrlTrace['xactDdl']);
        self::assertSame($ctrlTrace['xactBefore'], $ctrlTrace['xactJournal']);
        self::assertNotSame($ctrlTrace['pidDdl'], $controlReport->diff->snapshot->session['pid']);

        // Idempotent repeat on control: ZERO new DDL
        $controlRepeat = $apply->handle($controlPlan);
        self::assertSame([], $controlRepeat->applied);
        self::assertSame(0, $controlRepeat->groupTraces[0]['ddlCount']);
        self::assertSame($controlReport->diff->actualDigest, $controlRepeat->diff->actualDigest);

        // 2. Apply full profile (Central Platform, Tenant Platform, Tenant Module) on app_a using schema-map expectedCatalog!
        $allowedApp = $this->appAllowedSets();
        $appPolicy = $this->buildProfilePolicy($app, 't02-app-a', 'app', 'app_a');
        $appPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $appPolicy))
            ->handle($allowedApp, 'app_a');

        $appReport = $apply->handle($appPlan);
        self::assertCount(count($appPlan->migrations), $appReport->applied);
        self::assertTrue($appReport->diff->matches);
        self::assertNotNull($appReport->diff->expectedDigest);
        self::assertSame($appReport->diff->expectedDigest, $appReport->diff->actualDigest);

        // Verify control tables are ABSENT on app_a, and med_files + dlv_installations exist physically!
        $appTables = $appReport->diff->snapshot->schemaTables();
        self::assertNotContains('corex_scope_routes', $appTables);
        self::assertNotContains('corex_scope_tickets', $appTables);
        self::assertNotContains('corex_provider_observations', $appTables);
        self::assertContains('med_files', $appTables);
        self::assertNotContains('pmn_med_files', $appTables);
        self::assertContains('dlv_installations', $appTables);

        // Verify mod_records ownership for corex-media module tables
        $mediaClaims = array_values(array_filter(
            $appReport->diff->snapshot->moduleRecords,
            static fn (array $r): bool => $r['module_name'] === 'axiomasoft/corex-media' && $r['record_type'] === 'table',
        ));
        self::assertContains('med_files', array_column($mediaClaims, 'reference'));

        // Verify single PID and single xact for EVERY group (DDL, claims for module, and journal) on app_a (N02 / T02-R1-02 / T02v2-R1-01)
        $appPostCommitPid = $appReport->diff->snapshot->session['pid'];
        foreach ($appReport->groupTraces as $trace) {
            self::assertSame($trace['pidBefore'], $trace['pidDdl'], "PID mismatch on group {$trace['group']}");
            self::assertSame($trace['pidBefore'], $trace['pidJournal'], "Journal PID mismatch on group {$trace['group']}");
            self::assertNotSame($trace['pidDdl'], $appPostCommitPid, "Post-commit verify PID must differ from DDL PID on {$trace['group']}");
            self::assertSame($trace['xactBefore'], $trace['xactDdl'], "Xact mismatch on group {$trace['group']}");
            self::assertSame($trace['xactBefore'], $trace['xactJournal'], "Journal xact mismatch on group {$trace['group']}");
            self::assertGreaterThan(0, $trace['ddlCount']);
            self::assertGreaterThan(0, $trace['journalCount']);
            if ($trace['lifecycle'] === SchemaLifecycle::Module->value) {
                self::assertSame($trace['pidBefore'], $trace['pidClaims']);
                self::assertSame($trace['xactBefore'], $trace['xactClaims']);
                self::assertGreaterThan(0, $trace['claimsCount']);
            }
        }

        // Idempotent repeat on app_a: ZERO new DDL, identical digest!
        $appRepeat = $apply->handle($appPlan);
        self::assertSame([], $appRepeat->applied);
        self::assertCount(count($appPlan->migrations), $appRepeat->alreadyApplied);
        foreach ($appRepeat->groupTraces as $trace) {
            self::assertSame(0, $trace['ddlCount'], "Repeat must execute 0 DDL on {$trace['group']}");
        }
        self::assertSame($appReport->diff->actualDigest, $appRepeat->diff->actualDigest);

        // 3. Replay control on independent replay_control DB in a fresh app instance (N02)
        $replayControlApp = $this->bootFreshApp();
        $replayControlApp['config']->set('database.connections.control.database', $this->dbName($app, 'replay_control'));
        $replayControlApp->make('db')->purge('control');
        $rcCompare = new CompareSchema($replayControlApp->make('db'), $replayControlApp->make(SchemaMigrator::class));
        $rcPolicy = $this->buildProfilePolicy($replayControlApp, 't02-rc', 'control', 'control');
        $rcPlan = (new PlanSchema($replayControlApp->make(SchemaSets::class), $replayControlApp['config'], $replayControlApp->make('migrator'), $rcPolicy))
            ->handle([DeliverySchemaSets::CONTROL_SET_ID], 'control');
        $rcReport = (new ApplySchema($replayControlApp->make('db'), $replayControlApp->make(SchemaMigrator::class), $rcCompare))->handle($rcPlan);
        $ctrlReplayDiff = $rcCompare->compareSnapshots($controlReport->diff->snapshot, $rcReport->diff->snapshot, $controlPlan);
        self::assertTrue($ctrlReplayDiff->matches);
        self::assertSame($rcReport->diff->actualDigest, $controlReport->diff->actualDigest);

        // 4. N02 Independent Replay on clean replay_app DB using fresh app instance
        $replayApp = $this->bootFreshApp();
        $replayApp['config']->set('database.default', 'replay_app');
        $replayCompare = new CompareSchema($replayApp->make('db'), $replayApp->make(SchemaMigrator::class));
        $replayPolicy = $this->buildProfilePolicy($replayApp, 't02-replay-app', 'app', 'replay_app');
        $replayPlan = (new PlanSchema($replayApp->make(SchemaSets::class), $replayApp['config'], $replayApp->make('migrator'), $replayPolicy))
            ->handle($allowedApp, 'replay_app');
        $replayReport = (new ApplySchema($replayApp->make('db'), $replayApp->make(SchemaMigrator::class), $replayCompare))
            ->handle($replayPlan);

        $n02Diff = $compare->compareSnapshots($appReport->diff->snapshot, $replayReport->diff->snapshot, $appPlan);
        self::assertTrue($n02Diff->matches, 'Actual catalog must match independently replayed catalog');
        self::assertSame($replayReport->diff->actualDigest, $appReport->diff->actualDigest);
        self::assertSame([], $n02Diff->missing);
        self::assertSame([], $n02Diff->extra);
        self::assertSame([], $n02Diff->changed);
        self::assertSame([], $n02Diff->ownerMismatch);

        // Write P4 evidence snapshots with real command and verified status (no hardcoded fake EXIT_CODE)
        $evidenceDir = getenv('T02_EVIDENCE_DIR');
        if (is_string($evidenceDir) && $evidenceDir !== '' && is_dir($evidenceDir)) {
            $realCmd = PHP_BINARY.' '.implode(' ', $_SERVER['argv'] ?? ['vendor/bin/phpunit']);
            $sha = (string) (getenv('CANDIDATE_SHA') ?: 'uncommitted');
            file_put_contents(
                "{$evidenceDir}/p4-{$this->profile}-apply.json",
                json_encode([
                    'profile' => $this->profile,
                    'control' => $controlReport->toArray(),
                    'app' => $appReport->toArray(),
                    'appRepeat' => $appRepeat->toArray(),
                    'n02ReplayDiff' => $n02Diff->toArray(),
                    'controlSysId' => $controlSysId,
                    'appSysId' => $appSysId,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
            file_put_contents(
                "{$evidenceDir}/p4-{$this->profile}-sql.log",
                "# COMMAND: {$realCmd}\n"
                ."# ENV: APP_ENV=testing PROFILE={$this->profile} DB_APP={$appReport->database} DB_CONTROL={$controlReport->database} SHA={$sha}\n"
                ."# TEST_CASE: SchemaReplayTest::testControlAndAppIsolatedApplyReplayAndIdempotentRepeat (assertions_verified=true)\n"
                ."-- CONTROL SQL (no data) --\n".implode("\n", $controlReport->sqlLog)."\n"
                ."-- APP SQL (no data) --\n".implode("\n", $appReport->sqlLog)."\n",
            );
        }
    }

    public function test_second_database_does_not_accept_first_database_journal(): void
    {
        $appA = $this->bootFreshApp();
        $this->resetDisposable($appA, 'app_a');
        $this->resetDisposable($appA, 'app_b');

        $allowed = $this->appAllowedSets();
        $policyA = $this->buildProfilePolicy($appA, 't02-db-a', 'app', 'app_a');
        $planA = (new PlanSchema($appA->make(SchemaSets::class), $appA['config'], $appA->make('migrator'), $policyA))
            ->handle($allowed, 'app_a');
        $compareA = new CompareSchema($appA->make('db'), $appA->make(SchemaMigrator::class));
        $reportA = (new ApplySchema($appA->make('db'), $appA->make(SchemaMigrator::class), $compareA))->handle($planA);
        self::assertTrue($reportA->diff->matches);

        // Negative injection 1: try to apply AND compare planA (for app_a) when connection 'app_a' points to empty app_b!
        $appTampered = $this->bootFreshApp();
        $appTampered['config']->set('database.connections.app_a.host', (string) (getenv('T02_PG_APP_B_HOST') ?: 't02-pg-app-b'));
        $appTampered['config']->set('database.connections.app_a.database', $this->dbName($appTampered, 'app_b'));
        $appTampered->make('db')->purge('app_a');
        $tamperedCompare = new CompareSchema($appTampered->make('db'), $appTampered->make(SchemaMigrator::class));
        try {
            $tamperedCompare->handle($planA);
            self::fail('Expected SchemaSplitConnectionException(foreign_database) from CompareSchema on app_b.');
        } catch (SchemaSplitConnectionException $e) {
            self::assertSame('foreign_database', $e->errorCode);
        }
        try {
            (new ApplySchema($appTampered->make('db'), $appTampered->make(SchemaMigrator::class), $tamperedCompare))->handle($planA);
            self::fail('Expected SchemaSplitConnectionException(foreign_database) from ApplySchema on app_b.');
        } catch (SchemaSplitConnectionException $e) {
            self::assertSame('foreign_database', $e->errorCode);
        }

        // Verify app_b is still completely empty and does NOT inherit app_a's migrations journal!
        $appB = $this->bootFreshApp();
        $appB['config']->set('database.default', 'app_b');
        $policyB = $this->buildProfilePolicy($appB, 't02-db-b', 'app', 'app_b');
        $planB = (new PlanSchema($appB->make(SchemaSets::class), $appB['config'], $appB->make('migrator'), $policyB))
            ->handle($allowed, 'app_b');
        $compareB = new CompareSchema($appB->make('db'), $appB->make(SchemaMigrator::class));
        $preDiffB = $compareB->handle($planB);
        self::assertSame(SchemaDiff::STATE_BEFORE_CLEAN, $preDiffB->state);
        self::assertSame([], $preDiffB->journalApplied);
        self::assertCount(count($planB->migrations), $preDiffB->journalPending);

        // Applying on app_b runs ALL migrations fresh and reaches identical catalog digest as app_a!
        $reportB = (new ApplySchema($appB->make('db'), $appB->make(SchemaMigrator::class), $compareB))->handle($planB);
        self::assertCount(count($planB->migrations), $reportB->applied);
        self::assertSame($reportA->diff->actualDigest, $reportB->diff->actualDigest);

        // T02-R1-06: Even AFTER app_b has the IDENTICAL schema & journal as app_a, CompareSchema(planA) against app_b MUST reject with foreign_database!
        try {
            $tamperedCompare->handle($planA);
            self::fail('Expected SchemaSplitConnectionException(foreign_database) even when app_b has identical schema.');
        } catch (SchemaSplitConnectionException $e) {
            self::assertSame('foreign_database', $e->errorCode);
        }

        // T02-R1-06: Wrong current_schema() (search_path mismatch) MUST fail with foreign_schema!
        $wrongSchemaConn = $appB->make('db')->connection('app_b');
        $wrongSchemaConn->statement('CREATE SCHEMA IF NOT EXISTS t02_wrong_schema');
        $wrongSchemaConn->statement('SET search_path TO t02_wrong_schema');
        try {
            $compareB->handle($planB);
            self::fail('Expected SchemaSplitConnectionException(foreign_schema) when current_schema() != planned schema.');
        } catch (SchemaSplitConnectionException $e) {
            self::assertSame('foreign_schema', $e->errorCode);
        } finally {
            $wrongSchemaConn->statement('SET search_path TO public');
            $wrongSchemaConn->statement('DROP SCHEMA IF EXISTS t02_wrong_schema CASCADE');
        }
    }

    public function test_concurrent_two_process_apply_serializes_with_real_lock_overlap(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'app_a');

        $appAHost = (string) (getenv('T02_PG_APP_A_HOST') ?: 't02-pg-app-a');
        $appADb = $this->dbName($app, 'app_a');
        $worker = __DIR__.'/Support/concurrent-apply-worker.php';
        $tmpDir = sys_get_temp_dir().'/t02-conc-'.bin2hex(random_bytes(4));
        mkdir($tmpDir, 0755, true);
        $signalFile = $tmpDir.'/p1-locked.json';
        $releaseFile = $tmpDir.'/p1-release';

        $baseEnv = [
            'APP_ENV' => 'testing',
            'PROFILE' => $this->profile,
            'PROFILE_PLAN_SHA256' => (string) getenv('PROFILE_PLAN_SHA256'),
            'T02_WORKER_DB_HOST' => $appAHost,
            'T02_WORKER_DB_NAME' => $appADb,
        ];

        // T02-R1-05: Process 1 connects as alias `app_a` and pauses BETWEEN groups (after tenant:platform commits, before tenant:module).
        // Process 2 connects as a DIFFERENT alias `pgsql` to the SAME physical database `t02_app_a`!
        $p1 = new Process([PHP_BINARY, $worker], getcwd(), $baseEnv + [
            'T02_WORKER_CONN_ALIAS' => 'app_a',
            'T02_PAUSE_BETWEEN_GROUPS' => '1',
            'T02_HOLD_MS' => '5000',
            'T02_SIGNAL_FILE' => $signalFile,
            'T02_RELEASE_FILE' => $releaseFile,
        ]);
        $p2 = new Process([PHP_BINARY, $worker], getcwd(), $baseEnv + [
            'T02_WORKER_CONN_ALIAS' => 'pgsql',
            'T02_PAUSE_BETWEEN_GROUPS' => '0',
            'T02_HOLD_MS' => '0',
            'T02_SIGNAL_FILE' => '',
            'T02_RELEASE_FILE' => '',
        ]);

        try {
            $p1->start();

            // Wait until Process 1 commits tenant:platform and pauses between groups while STILL holding outer session lock!
            $deadline = microtime(true) + 15.0;
            while (! is_file($signalFile) && microtime(true) < $deadline) {
                usleep(20_000);
            }
            self::assertFileExists($signalFile, 'Process 1 did not reach inter-group hold in time: '.$p1->getErrorOutput());
            $p1Info = json_decode((string) file_get_contents($signalFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('between_groups', $p1Info['phase']);
            $p1Pid = (int) $p1Info['pid'];

            // Start Process 2 on alias `pgsql` while Process 1 (`app_a`) is paused between groups!
            $p2->start();

            // 3rd observer checks pg_stat_activity + pg_blocking_pids() for real advisory lock overlap across aliases!
            $observer = $app->make('db')->connection('app_a');
            $observedWaiterPid = null;
            $observedBlockers = [];
            $waitDeadline = microtime(true) + 5.0;
            while (microtime(true) < $waitDeadline) {
                $rows = $observer->select(
                    "SELECT pid, pg_blocking_pids(pid) AS blockers, wait_event_type, wait_event
                       FROM pg_stat_activity
                      WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event = 'advisory'",
                    [],
                    false,
                );
                if ($rows !== []) {
                    $observedWaiterPid = (int) $rows[0]->pid;
                    $rawBlockers = trim((string) $rows[0]->blockers, '{}');
                    $observedBlockers = $rawBlockers === '' ? [] : array_map('intval', explode(',', $rawBlockers));
                    break;
                }
                usleep(25_000);
            }

            // Release Process 1 after observing real cross-alias inter-group contention!
            file_put_contents($releaseFile, 'go');

            $p1->wait();
            $p2->wait();

            self::assertSame(0, $p1->getExitCode(), 'Process 1 failed: '.$p1->getErrorOutput());
            self::assertSame(0, $p2->getExitCode(), 'Process 2 failed: '.$p2->getErrorOutput());

            $r1 = json_decode($p1->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $r2 = json_decode($p2->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            // Prove real overlap across aliases (`app_a` vs `pgsql`): distinct PIDs, PG advisory blocker observed, and p2 lockWaitMs > 0!
            $p2Pid = (int) $r2['groupTraces'][0]['pidBefore'];
            self::assertNotSame($p1Pid, $p2Pid);
            self::assertSame($p2Pid, $observedWaiterPid, 'Observer must see Process 2 (pgsql) waiting on PG advisory lock held by Process 1 (app_a)');
            self::assertContains($p1Pid, $observedBlockers, 'Observer must confirm Process 1 blocks Process 2 between groups');
            self::assertGreaterThan(0.0, (float) $r2['groupTraces'][0]['lockWaitMs']);

            // Exactly ONE process ran DDL; the second ran ZERO DDL and returned already-applied!
            self::assertGreaterThan(0, count($r1['applied']));
            self::assertSame([], $r2['applied']);
            foreach ($r2['groupTraces'] as $trace) {
                self::assertSame(0, $trace['ddlCount']);
            }
            self::assertSame($r1['diff']['actualDigest'], $r2['diff']['actualDigest']);
            self::assertSame([], $r2['diff']['journalDuplicates']);

            // Lock timeout negative injection across different aliases (`pgsql` holds lock, `app_a` times out)
            $shortPolicy = $this->buildProfilePolicy($app, 't02-timeout', 'app', 'app_a', lockTimeoutMs: 150);
            $shortPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $shortPolicy))
                ->handle($this->appAllowedSets(), 'app_a');

            $blockerApp = $this->bootFreshApp();
            $blockerConn = $blockerApp->make('db')->connection('pgsql');
            $exactKey = ApplySchema::advisoryLockKey($appADb, 'public');
            $blockerConn->selectOne('SELECT pg_advisory_lock(?, ?)', [$shortPlan->advisoryLockNamespace, $exactKey], false);
            try {
                $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
                try {
                    (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($shortPlan);
                    self::fail('Expected SchemaLockTimeoutException(lock_timeout) when competing runner holds lock on another alias.');
                } catch (SchemaLockTimeoutException $e) {
                    self::assertSame('lock_timeout', $e->errorCode);
                }
            } finally {
                $blockerConn->selectOne('SELECT pg_advisory_unlock(?, ?)', [$shortPlan->advisoryLockNamespace, $exactKey], false);
            }

            $evidenceDir = getenv('T02_EVIDENCE_DIR');
            if (is_string($evidenceDir) && $evidenceDir !== '' && is_dir($evidenceDir)) {
                file_put_contents(
                    "{$evidenceDir}/p4-{$this->profile}-concurrency.json",
                    json_encode([
                        'pid1' => $p1Pid,
                        'pid2' => $p2Pid,
                        'alias1' => 'app_a',
                        'alias2' => 'pgsql',
                        'pausePhase' => 'between_groups',
                        'observedWaiterPid' => $observedWaiterPid,
                        'observedBlockers' => $observedBlockers,
                        'p1OuterLockHoldMs' => $r1['groupTraces'][0]['outerLockHoldMs'] ?? $r1['groupTraces'][0]['lockHoldMs'],
                        'p2LockWaitMs' => $r2['groupTraces'][0]['lockWaitMs'],
                        'p1AppliedCount' => count($r1['applied']),
                        'p2AppliedCount' => count($r2['applied']),
                        'catalogDigest' => $r1['diff']['actualDigest'],
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                );
            }
        } finally {
            foreach ([$signalFile, $releaseFile] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    }

    public function test_crash_recovery_after_ddl_before_journal_after_commit_and_drift_matrix(): void
    {
        $studioV1Provider = $this->providerOf([
            new SchemaSet(
                package: self::STUDIO_PACKAGE,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: $this->fixturesDir.'/studio-pickup-v1',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['axiomasoft/packman-modules:tenant'],
            ),
        ]);

        // Capture clean expected snapshots for test-only subsets so CompareSchema never bypasses baseline checks.
        $platBaseline = $this->captureCleanFixtureBaseline([], [['flexcms/delivery:tenant']]);
        $prereqBaseline = $this->captureCleanFixtureBaseline([], [['axiomasoft/packman-modules:tenant']]);
        $modBaseline = $this->captureCleanFixtureBaseline(
            [$studioV1Provider],
            [['axiomasoft/packman-modules:tenant'], [self::STUDIO_SET_ID]],
        );

        $app = $this->bootFreshApp([$studioV1Provider]);
        $this->resetDisposable($app, 'app_a');
        $this->resetDisposable($app, 'app_b');

        $appADb = $this->dbName($app, 'app_a');
        $db = $app->make('db')->connection('app_a');
        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));

        // --- CRASH 1A: Failure AFTER DDL BEFORE journal mark on PLATFORM set ---
        $platSets = ['flexcms/delivery:tenant'];
        $platPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('crash-plat', $this->profile, $appADb, $platSets, expectedCatalog: $platBaseline)))
            ->handle($platSets, 'app_a');
        $crashHooks = new SchemaExecutionHooks(
            afterDdlBeforeJournal: static function (Connection $c, string $groupKey, string $mig): void {
                throw new RuntimeException("simulated_crash_after_ddl:{$groupKey}:{$mig}");
            },
        );
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $crashHooks))->handle($platPlan);
            self::fail('Expected simulated crash after Platform DDL.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('simulated_crash_after_ddl:', $e->getMessage());
        }
        $snapAfterPlatCrash = $compare->captureSnapshot('app_a');
        self::assertSame([], $snapAfterPlatCrash->schemaTables());
        self::assertSame([], $snapAfterPlatCrash->appliedMigrationNames());

        // --- CRASH 1C (T02v2-R1-01): Drift injected in beforeCommit aborts BEFORE COMMIT and rolls back DDL + journal ---
        $preCommitDriftHooks = new SchemaExecutionHooks(
            beforeCommit: static function (Connection $c, string $groupKey): void {
                $c->statement('ALTER TABLE dlv_installations ADD COLUMN t02_precommit_drift text NULL');
            },
        );
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $preCommitDriftHooks))->handle($platPlan);
            self::fail('Expected SchemaDriftException(structure_mismatch) on pre-commit drift injection.');
        } catch (SchemaDriftException $e) {
            self::assertSame(SchemaDiff::STATE_STRUCTURE_MISMATCH, $e->errorCode);
        }
        $snapAfterPreCommitDrift = $compare->captureSnapshot('app_a');
        self::assertSame([], $snapAfterPreCommitDrift->schemaTables(), 'Pre-commit drift must roll back all group DDL');
        self::assertSame([], $snapAfterPreCommitDrift->appliedMigrationNames(), 'Pre-commit drift must roll back journal');

        // --- CRASH 1D (T02v2-R1-01): Intermediate group drift injected in beforeCommit aborts BEFORE COMMIT against intermediateCatalogs ---
        $modSetsPre = ['axiomasoft/packman-modules:tenant', self::STUDIO_SET_ID];
        $modPlanPre = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('precommit-inter', $this->profile, $appADb, $modSetsPre, expectedCatalog: $modBaseline, intermediateCatalogs: [$this->prefixKeyOf($prereqBaseline) => $prereqBaseline])))
            ->handle($modSetsPre, 'app_a');
        $interDriftHooks = new SchemaExecutionHooks(
            beforeCommit: static function (Connection $c, string $groupKey): void {
                if ($groupKey === 'tenant:platform') {
                    $c->statement('CREATE TABLE t02_inter_precommit_drift (id integer PRIMARY KEY)');
                }
            },
        );
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $interDriftHooks))->handle($modPlanPre);
            self::fail('Expected SchemaDriftException(structure_mismatch) on intermediate-group pre-commit drift.');
        } catch (SchemaDriftException $e) {
            self::assertSame(SchemaDiff::STATE_STRUCTURE_MISMATCH, $e->errorCode);
        }
        $snapAfterInterDrift = $compare->captureSnapshot('app_a');
        self::assertSame([], $snapAfterInterDrift->schemaTables(), 'Intermediate pre-commit drift must roll back group 0 DDL');
        self::assertSame([], $snapAfterInterDrift->appliedMigrationNames(), 'Intermediate pre-commit drift must roll back group 0 journal');

        // --- CRASH 1B: Failure AFTER DDL BEFORE journal mark on MODULE set ---
        $prereqPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('prereq', $this->profile, $appADb, ['axiomasoft/packman-modules:tenant'], expectedCatalog: $prereqBaseline)))
            ->handle(['axiomasoft/packman-modules:tenant'], 'app_a');
        (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($prereqPlan);

        $modSets = ['axiomasoft/packman-modules:tenant', self::STUDIO_SET_ID];
        $modPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('crash-mod', $this->profile, $appADb, $modSets, expectedCatalog: $modBaseline, intermediateCatalogs: [$this->prefixKeyOf($prereqBaseline) => $prereqBaseline])))
            ->handle($modSets, 'app_a');
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $crashHooks))->handle($modPlan);
            self::fail('Expected simulated crash after Module DDL.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('simulated_crash_after_ddl:', $e->getMessage());
        }
        $snapAfterModCrash = $compare->captureSnapshot('app_a');
        self::assertNotContains('cst_pickup_points', $snapAfterModCrash->schemaTables());
        self::assertNotContains('2026_12_15_810010_create_cst_pickup_tables', $snapAfterModCrash->appliedMigrationNames());
        self::assertSame([], $snapAfterModCrash->moduleRecords);

        // --- CRASH 2: Failure AFTER COMMIT BEFORE returning control to caller ---
        $postCommitHooks = new SchemaExecutionHooks(
            afterCommitBeforeReturn: static function (string $groupKey): void {
                if ($groupKey === 'tenant:module') {
                    throw new RuntimeException('simulated_crash_after_commit');
                }
            },
        );
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $postCommitHooks))->handle($modPlan);
            self::fail('Expected simulated crash after COMMIT.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_crash_after_commit', $e->getMessage());
        }
        // Retry without emergency down(): reconciles journal + catalog and returns applied_clean with 0 DDL!
        $reconciled = (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($modPlan);
        self::assertSame([], $reconciled->applied);
        self::assertTrue($reconciled->diff->matches);
        self::assertSame(SchemaDiff::STATE_APPLIED_CLEAN, $reconciled->diff->state);
        $cleanExpectedSnap = $reconciled->diff->snapshot;

        // --- N02 DRIFT CASE C: Extra rogue column detected with firstDifference + setId ---
        $db->statement('ALTER TABLE cst_pickup_points ADD COLUMN rogue_col text');
        $driftDiff = $compare->handle($modPlan);
        self::assertFalse($driftDiff->matches);
        self::assertSame(SchemaDiff::STATE_STRUCTURE_MISMATCH, $driftDiff->state);
        self::assertNotNull($driftDiff->firstDifference);
        self::assertSame('extra', $driftDiff->firstDifference['category']);
        self::assertSame('cst_pickup_points.rogue_col', $driftDiff->firstDifference['name']);
        self::assertSame(self::STUDIO_SET_ID, $driftDiff->firstDifference['setId']);
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($modPlan);
            self::fail('Expected SchemaDriftException(structure_mismatch) on extra column.');
        } catch (SchemaDriftException $e) {
            self::assertSame(SchemaDiff::STATE_STRUCTURE_MISMATCH, $e->errorCode);
        }
        $db->statement('ALTER TABLE cst_pickup_points DROP COLUMN rogue_col');

        // --- N02 DRIFT CASE E: Owner mismatch detected ---
        $db->statement("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 't02_legacy_owner') THEN CREATE ROLE t02_legacy_owner NOLOGIN; END IF; END \$\$");
        $db->statement('ALTER TABLE cst_pickup_points OWNER TO t02_legacy_owner');
        $ownerDiff = $compare->handle($modPlan);
        self::assertFalse($ownerDiff->matches);
        self::assertNotSame($cleanExpectedSnap->catalogDigest, $ownerDiff->actualDigest);
        self::assertNotEmpty($ownerDiff->ownerMismatch);
        self::assertSame('cst_pickup_points', $ownerDiff->ownerMismatch[0]['name']);
        self::assertSame('t02_legacy_owner', $ownerDiff->ownerMismatch[0]['actual']);
        $db->statement('ALTER TABLE cst_pickup_points OWNER TO postgres');

        // --- MATRIX CASE A: journal_without_schema (Before snapshot + Has journal entry) ---
        $this->resetDisposable($app, 'app_a');
        $db->statement('CREATE TABLE migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL)');
        $db->table('migrations')->insert(['migration' => '2026_12_15_000020_create_dlv_tables', 'batch' => 1]);
        $jwsDiff = $compare->handle($platPlan);
        self::assertSame(SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA, $jwsDiff->state);
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($platPlan);
            self::fail('Expected SchemaDriftException(journal_without_schema).');
        } catch (SchemaDriftException $e) {
            self::assertSame(SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA, $e->errorCode);
        }

        // --- MATRIX CASE B: schema_without_journal (After snapshot + No journal entry) ---
        $this->resetDisposable($app, 'app_a');
        $db->statement('CREATE TABLE dlv_installations (installation_id uuid PRIMARY KEY)');
        $swjDiff = $compare->handle($platPlan);
        self::assertSame(SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL, $swjDiff->state);
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($platPlan);
            self::fail('Expected SchemaDriftException(schema_without_journal).');
        } catch (SchemaDriftException $e) {
            self::assertSame(SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL, $e->errorCode);
        }
    }

    /**
     * T02-R1-02: Split-connection DDL is blocked BEFORE SQL executes on app-B (both unopened and already-open connections,
     * and even when followed by local DDL), leaving app-A, app-B, and mod_records 100% unchanged.
     */
    public function test_r2_split_connection_blocked_before_sql_with_both_dbs_and_mod_records_unchanged(): void
    {
        $prereqBaseline = $this->captureCleanFixtureBaseline([], [['axiomasoft/packman-modules:tenant']]);
        $app = $this->bootFreshApp([
            $this->providerOf([
                new SchemaSet('test/split', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/split-connection', 1, ['pgsql'], SchemaLifecycle::Module, prerequisiteSets: ['axiomasoft/packman-modules:tenant']),
            ]),
        ]);
        $this->resetDisposable($app, 'app_a');
        $this->resetDisposable($app, 'app_b');

        $appADb = $this->dbName($app, 'app_a');
        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));

        // Seed mod_records prerequisite on app_a to verify mod_records remains untouched on split_connection abort.
        $prereqPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('split-prereq', $this->profile, $appADb, ['axiomasoft/packman-modules:tenant'], expectedCatalog: $prereqBaseline)))
            ->handle(['axiomasoft/packman-modules:tenant'], 'app_a');
        (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($prereqPlan);

        $beforeA = $compare->captureSnapshot('app_a');
        $beforeB = $compare->captureSnapshot('app_b');

        // Case 1: app_b is NOT yet open (ConnectionEstablished blocks pre-SQL)
        $app->make('db')->purge('app_b');
        $splitSets1 = ['axiomasoft/packman-modules:tenant', 'test/split:tenant'];
        $splitExpected1 = $this->cloneSnapshotWithExtraRelations($beforeA, ['cst_split_leak']);
        $splitPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('split-1', $this->profile, $appADb, $splitSets1, expectedCatalog: $splitExpected1, previousCatalog: $beforeA, intermediateCatalogs: [$this->prefixKeyOf($beforeA) => $beforeA])))
            ->handle($splitSets1, 'app_a');
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($splitPlan);
            self::fail('Expected SchemaSplitConnectionException(split_connection) for unopened foreign connection.');
        } catch (SchemaSplitConnectionException $e) {
            self::assertSame('split_connection', $e->errorCode);
        }
        $afterA1 = $compare->captureSnapshot('app_a');
        $afterB1 = $compare->captureSnapshot('app_b');
        self::assertNotContains('cst_split_leak', $afterB1->schemaTables());
        self::assertSame($beforeB->catalogDigest, $afterB1->catalogDigest);
        self::assertSame($beforeA->catalogDigest, $afterA1->catalogDigest);
        self::assertSame($beforeA->appliedMigrationNames(), $afterA1->appliedMigrationNames());
        self::assertSame($beforeA->moduleRecords, $afterA1->moduleRecords);

        // Case 2: app_b IS ALREADY open before apply, AND migration attempts foreign DDL + subsequent local DDL!
        $tmpSplitDir = sys_get_temp_dir().'/t02-split-local-'.bin2hex(random_bytes(4));
        mkdir($tmpSplitDir, 0755, true);
        file_put_contents($tmpSplitDir.'/2026_12_15_900051_split_plus_local.php', <<<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        app(DatabaseManager::class)->connection('app_b')->statement('CREATE TABLE cst_split_leak (id uuid PRIMARY KEY)');
        $this->db()->statement('CREATE TABLE cst_local_after_split (id uuid PRIMARY KEY)');
    }
};
PHP);

        // Case 3 (T02-R1-02 critical): app_b is NOT open; migration catches first split_connection exception AND retries DDL!
        $tmpRetryDir = sys_get_temp_dir().'/t02-split-retry-'.bin2hex(random_bytes(4));
        mkdir($tmpRetryDir, 0755, true);
        file_put_contents($tmpRetryDir.'/2026_12_15_900052_split_retry_in_up.php', <<<'PHP'
<?php
declare(strict_types=1);
use FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        try {
            app(DatabaseManager::class)->connection('app_b')->selectOne('SELECT 1');
        } catch (SchemaSplitConnectionException) {
            // Retry accessing app_b with DDL after first failure inside the same up()!
        }
        app(DatabaseManager::class)->connection('app_b')->statement('CREATE TABLE cst_split_leak (id uuid PRIMARY KEY)');
    }
};
PHP);
        try {
            $app2 = $this->bootFreshApp([
                $this->providerOf([
                    new SchemaSet('test/split-local', 'tenant', SchemaScope::Tenant, $tmpSplitDir, 1, ['pgsql'], SchemaLifecycle::Module, prerequisiteSets: ['axiomasoft/packman-modules:tenant']),
                ]),
            ]);
            // Pre-open app_b connection so ConnectionEstablished does NOT fire — beforeExecuting MUST block before SQL!
            $app2->make('db')->connection('app_b')->selectOne('SELECT 1');
            $compare2 = new CompareSchema($app2->make('db'), $app2->make(SchemaMigrator::class));
            $splitSets2 = ['axiomasoft/packman-modules:tenant', 'test/split-local:tenant'];
            $splitExpected2 = $this->cloneSnapshotWithExtraRelations($beforeA, ['cst_split_leak', 'cst_local_after_split']);
            $splitPlan2 = (new PlanSchema($app2->make(SchemaSets::class), $app2['config'], $app2->make('migrator'), new SchemaPolicy('split-2', $this->profile, $appADb, $splitSets2, expectedCatalog: $splitExpected2, previousCatalog: $beforeA, intermediateCatalogs: [$this->prefixKeyOf($beforeA) => $beforeA])))
                ->handle($splitSets2, 'app_a');
            try {
                (new ApplySchema($app2->make('db'), $app2->make(SchemaMigrator::class), $compare2))->handle($splitPlan2);
                self::fail('Expected SchemaSplitConnectionException(split_connection) for already-open foreign connection.');
            } catch (SchemaSplitConnectionException $e) {
                self::assertSame('split_connection', $e->errorCode);
            }
            $afterA2 = $compare2->captureSnapshot('app_a');
            $afterB2 = $compare2->captureSnapshot('app_b');
            self::assertNotContains('cst_split_leak', $afterB2->schemaTables());
            self::assertNotContains('cst_local_after_split', $afterA2->schemaTables());
            self::assertSame($beforeB->catalogDigest, $afterB2->catalogDigest);
            self::assertSame($beforeA->catalogDigest, $afterA2->catalogDigest);
            self::assertSame($beforeA->moduleRecords, $afterA2->moduleRecords);

            // Execute Case 3 on live PG 17: retry on previously unopened app_b inside same up() MUST block BEFORE SQL!
            $app3 = $this->bootFreshApp([
                $this->providerOf([
                    new SchemaSet('test/split-retry', 'tenant', SchemaScope::Tenant, $tmpRetryDir, 1, ['pgsql'], SchemaLifecycle::Module, prerequisiteSets: ['axiomasoft/packman-modules:tenant']),
                ]),
            ]);
            $app3->make('db')->purge('app_b');
            $compare3 = new CompareSchema($app3->make('db'), $app3->make(SchemaMigrator::class));
            $splitSets3 = ['axiomasoft/packman-modules:tenant', 'test/split-retry:tenant'];
            $splitExpected3 = $this->cloneSnapshotWithExtraRelations($beforeA, ['cst_split_leak']);
            $splitPlan3 = (new PlanSchema($app3->make(SchemaSets::class), $app3['config'], $app3->make('migrator'), new SchemaPolicy('split-3', $this->profile, $appADb, $splitSets3, expectedCatalog: $splitExpected3, previousCatalog: $beforeA, intermediateCatalogs: [$this->prefixKeyOf($beforeA) => $beforeA])))
                ->handle($splitSets3, 'app_a');
            try {
                (new ApplySchema($app3->make('db'), $app3->make(SchemaMigrator::class), $compare3))->handle($splitPlan3);
                self::fail('Expected SchemaSplitConnectionException(split_connection) on retry inside same up().');
            } catch (SchemaSplitConnectionException $e) {
                self::assertSame('split_connection', $e->errorCode);
            }
            $afterA3 = $compare3->captureSnapshot('app_a');
            $afterB3 = $compare3->captureSnapshot('app_b');
            self::assertNotContains('cst_split_leak', $afterB3->schemaTables());
            self::assertSame($beforeB->catalogDigest, $afterB3->catalogDigest);
            self::assertSame($beforeA->catalogDigest, $afterA3->catalogDigest);
            self::assertSame($beforeA->appliedMigrationNames(), $afterA3->appliedMigrationNames());
            self::assertSame($beforeA->moduleRecords, $afterA3->moduleRecords);
        } finally {
            foreach ([$tmpSplitDir, $tmpRetryDir] as $d) {
                foreach (glob($d.'/*') ?: [] as $f) {
                    unlink($f);
                }
                rmdir($d);
            }
        }
    }

    /**
     * T02-R1-05: If the physical PostgreSQL backend session holding the outer advisory lock is lost/reconnected
     * between migration groups, ApplySchema aborts with lock_session_lost BEFORE running the next group.
     */
    public function test_r2_lock_session_loss_between_groups_aborts_before_next_group(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'app_a');

        $policy = $this->buildProfilePolicy($app, 't02-lock-loss', 'app', 'app_a');
        $plan = (new PlanSchema(
            $app->make(SchemaSets::class),
            $app['config'],
            $app->make('migrator'),
            $policy,
        ))->handle($this->appAllowedSets(), 'app_a');

        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
        $reconnected = false;
        $hooks = new SchemaExecutionHooks(
            afterCommitBeforeReturn: static function (string $groupKey) use ($app, &$reconnected): void {
                if ($groupKey === 'central:platform') {
                    // Close the session holding pg_advisory_lock and open a brand-new PG backend PID!
                    $app->make('db')->connection('app_a')->reconnect();
                    $reconnected = true;
                }
            },
        );

        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $hooks))->handle($plan);
            self::fail('Expected SchemaLockTimeoutException(lock_session_lost) when session reconnects between groups.');
        } catch (SchemaLockTimeoutException $e) {
            self::assertSame('lock_session_lost', $e->errorCode);
            self::assertArrayHasKey('expectedPid', $e->context);
            self::assertArrayHasKey('actualPid', $e->context);
            self::assertNotSame($e->context['expectedPid'], $e->context['actualPid']);
        }
        self::assertTrue($reconnected);

        // Tenant Platform & Tenant Module groups must NOT have executed after lock session loss!
        $after = $compare->captureSnapshot('app_a');
        self::assertNotContains('dlv_installations', $after->schemaTables());
        self::assertNotContains('mod_records', $after->schemaTables());
        self::assertNotContains('med_files', $after->schemaTables());
    }

    /**
     * T02-R1-01: Disallow matches=true when expectedDigest=null; standalone CLI detects med_files.r1_extra
     * and dropped corex_provider_observations without any manual test-supplied baseline.
     */
    public function test_r2_drift_detection_without_manual_baseline_and_baseline_missing_blocked(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'control');
        $this->resetDisposable($app, 'app_a');
        $appADb = $this->dbName($app, 'app_a');
        $controlDb = $this->dbName($app, 'control');

        // 1. Apply control and app via standalone CLI (`php artisan flexcms:schema`)
        $applyCtrl = $this->runArtisanSchema(['--mode=apply', '--connection=control', '--database='.$controlDb, '--json']);
        self::assertSame(0, $applyCtrl->getExitCode(), $applyCtrl->getOutput().$applyCtrl->getErrorOutput());
        $applyApp = $this->runArtisanSchema(['--mode=apply', '--connection=pgsql', '--database='.$appADb, '--json']);
        self::assertSame(0, $applyApp->getExitCode(), $applyApp->getOutput().$applyApp->getErrorOutput());

        // 2. Directly prove CompareSchema NEVER returns matches=true when expectedCatalog is null!
        $noBaselinePolicy = new SchemaPolicy(
            releaseId: 'no-baseline',
            profile: $this->profile,
            expectedDatabase: $controlDb,
            allowedSetIds: [DeliverySchemaSets::CONTROL_SET_ID],
            expectedCatalog: null,
            expectedSets: $this->expectedSets(),
        );
        $noBaselinePlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $noBaselinePolicy))
            ->handle([DeliverySchemaSets::CONTROL_SET_ID], 'control');
        $noBaselineDiff = (new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class)))->handle($noBaselinePlan);
        self::assertFalse($noBaselineDiff->matches);
        self::assertNull($noBaselineDiff->expectedDigest);
        self::assertSame(SchemaDiff::STATE_BASELINE_MISSING, $noBaselineDiff->state);

        // 3. Inject extra column med_files.r1_extra -> standalone CLI compare AND apply MUST fail with firstDifference + setId!
        $appDb = $app->make('db')->connection('app_a');
        $appDb->statement('ALTER TABLE med_files ADD COLUMN r1_extra text');
        try {
            $cmpApp = $this->runArtisanSchema(['--mode=compare', '--connection=pgsql', '--database='.$appADb, '--json']);
            self::assertNotSame(0, $cmpApp->getExitCode(), 'CLI compare must exit non-zero on med_files.r1_extra');
            $cmpAppJson = json_decode($cmpApp->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($cmpAppJson['matches']);
            self::assertSame(SchemaDiff::STATE_STRUCTURE_MISMATCH, $cmpAppJson['state']);
            self::assertSame('med_files.r1_extra', $cmpAppJson['firstDifference']['name']);
            self::assertSame('axiomasoft/corex-media:tenant', $cmpAppJson['firstDifference']['setId']);
            self::assertArrayHasKey('snapshot', $cmpAppJson);
            self::assertArrayHasKey('relations', $cmpAppJson['snapshot']);

            $reapplyApp = $this->runArtisanSchema(['--mode=apply', '--connection=pgsql', '--database='.$appADb, '--json']);
            self::assertNotSame(0, $reapplyApp->getExitCode(), 'CLI apply must block on med_files.r1_extra drift');
            $reapplyAppJson = json_decode($reapplyApp->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(SchemaDiff::STATE_STRUCTURE_MISMATCH, $reapplyAppJson['error']);
        } finally {
            $appDb->statement('ALTER TABLE med_files DROP COLUMN IF EXISTS r1_extra');
        }

        // 4. Drop corex_provider_observations on control while keeping migrations row -> standalone CLI compare & apply MUST fail!
        $ctrlDbConn = $app->make('db')->connection('control');
        $ctrlDbConn->statement('DROP TABLE corex_provider_observations');
        $cmpCtrl = $this->runArtisanSchema(['--mode=compare', '--connection=control', '--database='.$controlDb, '--json']);
        self::assertNotSame(0, $cmpCtrl->getExitCode(), 'CLI compare must exit non-zero when corex_provider_observations is dropped');
        $cmpCtrlJson = json_decode($cmpCtrl->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($cmpCtrlJson['matches']);
        self::assertSame(SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA, $cmpCtrlJson['state']);
        self::assertSame('corex_provider_observations', $cmpCtrlJson['firstDifference']['name']);
        self::assertSame(DeliverySchemaSets::CONTROL_SET_ID, $cmpCtrlJson['firstDifference']['setId']);

        $reapplyCtrl = $this->runArtisanSchema(['--mode=apply', '--connection=control', '--database='.$controlDb, '--json']);
        self::assertNotSame(0, $reapplyCtrl->getExitCode(), 'CLI apply must block when control table is missing');
        $reapplyCtrlJson = json_decode($reapplyCtrl->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA, $reapplyCtrlJson['error']);

        // 5. T02-R1-01 subset & pre-DDL baseline checks on clean app_a:
        $this->resetDisposable($app, 'app_a');
        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));

        // 5a. Unapproved subset (no verified catalog baseline) MUST fail BEFORE any transaction/DDL (0 tables committed)!
        $badSubPlan = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--sets=axiomasoft/vaulter-core:core', '--json']);
        self::assertNotSame(0, $badSubPlan->getExitCode());
        self::assertSame(SchemaDiff::STATE_BASELINE_MISSING, json_decode($badSubPlan->getOutput(), true, flags: JSON_THROW_ON_ERROR)['error']);

        $badSubApply = $this->runArtisanSchema(['--mode=apply', '--connection=pgsql', '--database='.$appADb, '--sets=axiomasoft/vaulter-core:core', '--json']);
        self::assertNotSame(0, $badSubApply->getExitCode());
        self::assertSame(SchemaDiff::STATE_BASELINE_MISSING, json_decode($badSubApply->getOutput(), true, flags: JSON_THROW_ON_ERROR)['error']);
        self::assertSame([], $compare->captureSnapshot('app_a')->schemaTables(), 'No DDL may commit when baseline is missing!');
        self::assertSame([], $compare->captureSnapshot('app_a')->appliedMigrationNames());

        // 5b. Multi-group ApplySchema without intermediateCatalogs MUST reject BEFORE Group 0 DDL!
        $noInterPolicy = new SchemaPolicy(
            releaseId: 'no-inter',
            profile: $this->profile,
            expectedDatabase: $appADb,
            allowedSetIds: $this->appAllowedSets(),
            trustedRoots: $this->trustedRootsForApp($app),
            ownerPrefixes: $this->ownerPrefixes(),
            frozenMigrationHashes: $this->appHashes(),
            packageTablePrefixes: $this->packageTablePrefixes(),
            expectedCatalog: $this->mapExpectedCatalog('app', 'app_a', $appADb),
            expectedSets: $this->expectedSets(),
            intermediateCatalogs: [],
        );
        $noInterPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $noInterPolicy))
            ->handle($this->appAllowedSets(), 'app_a');
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($noInterPlan);
            self::fail('Expected SchemaDriftException(baseline_missing) when multi-group plan omits intermediateCatalogs.');
        } catch (SchemaDriftException $e) {
            self::assertSame(SchemaDiff::STATE_BASELINE_MISSING, $e->errorCode);
        }
        self::assertSame([], $compare->captureSnapshot('app_a')->schemaTables());

        // 5c. Approved group-prefix subset (Central Platform only) resolves its verified baseline and succeeds cleanly!
        $centralSets = implode(',', $this->profileSpec()['executionOrder']['app'][0]['sets']);
        $centralApply = $this->runArtisanSchema(['--mode=apply', '--connection=pgsql', '--database='.$appADb, '--sets='.$centralSets, '--json']);
        self::assertSame(0, $centralApply->getExitCode(), $centralApply->getOutput().$centralApply->getErrorOutput());
        $centralJson = json_decode($centralApply->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($centralJson['diff']['matches']);
        self::assertSame(SchemaDiff::STATE_APPLIED_CLEAN, $centralJson['diff']['state']);
        self::assertSame($this->profile === 'store' ? 62 : 10, count($centralJson['applied']));

        // 5d. With Central Platform applied, CompareSchema without intermediateCatalogs MUST NOT return partial_prefix!
        $unverifiedPrefixDiff = $compare->handle($noInterPlan);
        self::assertNotSame(SchemaDiff::STATE_PARTIAL_PREFIX, $unverifiedPrefixDiff->state);
        self::assertSame(SchemaDiff::STATE_BASELINE_MISSING, $unverifiedPrefixDiff->state);
    }

    /**
     * T02-R1-03: Missing table in schema map, intra-set duplicate table creation, and foreign-table ALTER are blocked before DDL.
     */
    public function test_r2_table_map_completeness_intra_set_duplicate_and_foreign_alter_blocked(): void
    {
        $app = $this->bootFreshApp();
        $appADb = $this->dbName($app, 'app_a');
        $controlDb = $this->dbName($app, 'control');

        // 1. Omitting a table from control schema-map -> incomplete_table_map before DDL!
        $incompleteSets = $this->expectedSets();
        $incompleteSets[DeliverySchemaSets::CONTROL_SET_ID]['migrations'][0]['tables'] = ['corex_scope_routes', 'corex_scope_tickets'];
        $incompletePolicy = new SchemaPolicy(
            releaseId: 'neg-incomplete-map',
            profile: $this->profile,
            expectedDatabase: $controlDb,
            allowedSetIds: [DeliverySchemaSets::CONTROL_SET_ID],
            trustedRoots: $this->trustedRootsForApp($app),
            expectedCatalog: $this->mapExpectedCatalog('control', 'control', $controlDb),
            expectedSets: $incompleteSets,
        );
        try {
            (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $incompletePolicy))
                ->handle([DeliverySchemaSets::CONTROL_SET_ID], 'control');
            self::fail('Expected SchemaPlanException(incomplete_table_map).');
        } catch (SchemaPlanException $e) {
            self::assertSame('incomplete_table_map', $e->errorCode);
        }

        // 2. Duplicate physical table/index creation, foreign-table ALTER/INDEX, and unknown targets -> blocked before DDL!
        $this->resetDisposable($app, 'app_a');
        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
        $beforeIdxSnap = $compare->captureSnapshot('app_a');

        $tmpDir = sys_get_temp_dir().'/t02-intradup-'.bin2hex(random_bytes(4));
        mkdir($tmpDir.'/dup', 0755, true);
        mkdir($tmpDir.'/samefile', 0755, true);
        mkdir($tmpDir.'/owner', 0755, true);
        mkdir($tmpDir.'/alterer', 0755, true);
        mkdir($tmpDir.'/idxdup', 0755, true);
        mkdir($tmpDir.'/idxforeign', 0755, true);
        mkdir($tmpDir.'/idxprefix', 0755, true);
        file_put_contents($tmpDir.'/dup/2026_12_15_910001_first.php', <<<'PHP'
<?php
use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void { $this->create('cst_same_tbl', fn (Blueprint $t) => $t->uuid('id')); }
};
PHP);
        file_put_contents($tmpDir.'/dup/2026_12_15_910002_second.php', <<<'PHP'
<?php
use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void { $this->create('cst_same_tbl', fn (Blueprint $t) => $t->uuid('id')); }
};
PHP);
        file_put_contents($tmpDir.'/samefile/2026_12_15_910003_same_file_dup.php', <<<'PHP'
<?php
use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        $this->create('cst_same_file_tbl', fn (Blueprint $t) => $t->uuid('id'));
        $this->create('cst_same_file_tbl', fn (Blueprint $t) => $t->uuid('id'));
    }
};
PHP);
        file_put_contents($tmpDir.'/owner/2026_12_15_910010_create_owner.php', <<<'PHP'
<?php
use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void { $this->create('cst_owned_tbl', fn (Blueprint $t) => $t->uuid('id')); }
};
PHP);
        file_put_contents($tmpDir.'/alterer/2026_12_15_910011_alter_foreign.php', <<<'PHP'
<?php
use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void { $this->schema()->table('cst_owned_tbl', fn (Blueprint $t) => $t->string('note')->nullable()); }
};
PHP);
        file_put_contents($tmpDir.'/idxdup/2026_12_15_910020_create_base.php', <<<'PHP'
<?php
use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        $this->create('cst_idx_tbl', fn (Blueprint $t) => $t->uuid('id'));
        $t = $this->db()->getQueryGrammar()->wrapTable('cst_idx_tbl');
        $this->db()->statement("CREATE INDEX IF NOT EXISTS cst_dup_idx_ix ON {$t} (id)");
    }
};
PHP);
        file_put_contents($tmpDir.'/idxdup/2026_12_15_910021_dup_idx.php', <<<'PHP'
<?php
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        $t = $this->db()->getQueryGrammar()->wrapTable('cst_idx_tbl');
        $this->db()->statement("CREATE INDEX IF NOT EXISTS cst_dup_idx_ix ON {$t} (id)");
    }
};
PHP);
        file_put_contents($tmpDir.'/idxforeign/2026_12_15_910030_foreign_idx.php', <<<'PHP'
<?php
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        $t = $this->db()->getQueryGrammar()->wrapTable('cst_owned_tbl');
        $this->db()->statement("CREATE INDEX IF NOT EXISTS cst_foreign_tbl_ix ON {$t} (id)");
    }
};
PHP);
        file_put_contents($tmpDir.'/idxprefix/2026_12_15_910040_foreign_prefix_idx.php', <<<'PHP'
<?php
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        $t = $this->db()->getQueryGrammar()->wrapTable('med_files');
        $this->db()->statement("CREATE INDEX IF NOT EXISTS cst_bad_prefix_ix ON {$t} (id)");
    }
};
PHP);

        try {
            $dupSet = new TaggedSchemaSets([
                $this->providerOf([new SchemaSet('studio/dup', 'tenant', SchemaScope::Tenant, $tmpDir.'/dup', 1)]),
            ]);
            $this->assertPlanFails(
                $dupSet,
                $app,
                new SchemaPolicy('neg-intradup', $this->profile, $appADb, ['studio/dup:tenant']),
                ['studio/dup:tenant'],
                'duplicate_table',
            );

            // 2b. Duplicate physical table creation WITHIN ONE SINGLE FILE -> duplicate_table before DDL!
            $sameFileSet = new TaggedSchemaSets([
                $this->providerOf([new SchemaSet('studio/samefile', 'tenant', SchemaScope::Tenant, $tmpDir.'/samefile', 1)]),
            ]);
            $this->assertPlanFails(
                $sameFileSet,
                $app,
                new SchemaPolicy('neg-samefile-dup', $this->profile, $appADb, ['studio/samefile:tenant']),
                ['studio/samefile:tenant'],
                'duplicate_table',
            );

            // 3. Altering a table owned by a DIFFERENT set (with dependency) -> foreign_table_alter before DDL!
            $alterSets = new TaggedSchemaSets([
                $this->providerOf([
                    new SchemaSet('studio/owner-a', 'tenant', SchemaScope::Tenant, $tmpDir.'/owner', 1),
                    new SchemaSet('studio/owner-b', 'tenant', SchemaScope::Tenant, $tmpDir.'/alterer', 1, prerequisiteSets: ['studio/owner-a:tenant']),
                ]),
            ]);
            $this->assertPlanFails(
                $alterSets,
                $app,
                new SchemaPolicy('neg-falter', $this->profile, $appADb, ['studio/owner-a:tenant', 'studio/owner-b:tenant']),
                ['studio/owner-a:tenant', 'studio/owner-b:tenant'],
                'foreign_table_alter',
            );

            // 3b. Altering a foreign table when the altering set is planned BEFORE the owner set WITHOUT prerequisite -> foreign_table_alter!
            $outOfOrderSets = new TaggedSchemaSets([
                $this->providerOf([
                    new SchemaSet('studio/0-alterer', 'tenant', SchemaScope::Tenant, $tmpDir.'/alterer', 1),
                    new SchemaSet('studio/z-owner', 'tenant', SchemaScope::Tenant, $tmpDir.'/owner', 1),
                ]),
            ]);
            $this->assertPlanFails(
                $outOfOrderSets,
                $app,
                new SchemaPolicy('neg-falter-ooo', $this->profile, $appADb, ['studio/0-alterer:tenant', 'studio/z-owner:tenant']),
                ['studio/0-alterer:tenant', 'studio/z-owner:tenant'],
                'foreign_table_alter',
            );

            // 3c. Altering an unknown table (no owner in plan and previousCatalog=null) -> unknown_alter_target!
            $unknownAlterSets = new TaggedSchemaSets([
                $this->providerOf([
                    new SchemaSet('studio/only-alterer', 'tenant', SchemaScope::Tenant, $tmpDir.'/alterer', 1),
                ]),
            ]);
            $this->assertPlanFails(
                $unknownAlterSets,
                $app,
                new SchemaPolicy('neg-unknown-alter', $this->profile, $appADb, ['studio/only-alterer:tenant']),
                ['studio/only-alterer:tenant'],
                'unknown_alter_target',
            );

            // 4a. T02v2-R1-02: Duplicate physical index name -> duplicate_index before DDL!
            $dupIdxSets = new TaggedSchemaSets([
                $this->providerOf([new SchemaSet('studio/idxdup', 'tenant', SchemaScope::Tenant, $tmpDir.'/idxdup', 1)]),
            ]);
            $this->assertPlanFails(
                $dupIdxSets,
                $app,
                new SchemaPolicy('neg-dup-idx', $this->profile, $appADb, ['studio/idxdup:tenant']),
                ['studio/idxdup:tenant'],
                'duplicate_index',
            );

            // 4b. T02v2-R1-02: Creating an index on a table owned by another set (both planning orders) -> foreign_index_target!
            $foreignIdxSets = new TaggedSchemaSets([
                $this->providerOf([
                    new SchemaSet('studio/owner-a', 'tenant', SchemaScope::Tenant, $tmpDir.'/owner', 1),
                    new SchemaSet('studio/indexer-b', 'tenant', SchemaScope::Tenant, $tmpDir.'/idxforeign', 1, prerequisiteSets: ['studio/owner-a:tenant']),
                ]),
            ]);
            $this->assertPlanFails(
                $foreignIdxSets,
                $app,
                new SchemaPolicy('neg-foreign-idx', $this->profile, $appADb, ['studio/owner-a:tenant', 'studio/indexer-b:tenant']),
                ['studio/owner-a:tenant', 'studio/indexer-b:tenant'],
                'foreign_index_target',
            );
            $foreignIdxOooSets = new TaggedSchemaSets([
                $this->providerOf([
                    new SchemaSet('studio/0-indexer', 'tenant', SchemaScope::Tenant, $tmpDir.'/idxforeign', 1),
                    new SchemaSet('studio/z-owner', 'tenant', SchemaScope::Tenant, $tmpDir.'/owner', 1),
                ]),
            ]);
            $this->assertPlanFails(
                $foreignIdxOooSets,
                $app,
                new SchemaPolicy('neg-foreign-idx-ooo', $this->profile, $appADb, ['studio/0-indexer:tenant', 'studio/z-owner:tenant']),
                ['studio/0-indexer:tenant', 'studio/z-owner:tenant'],
                'foreign_index_target',
            );

            // 4c. T02v2-R1-02: Creating an index on an unknown table -> unknown_index_target!
            $unknownIdxSets = new TaggedSchemaSets([
                $this->providerOf([new SchemaSet('studio/only-indexer', 'tenant', SchemaScope::Tenant, $tmpDir.'/idxforeign', 1)]),
            ]);
            $this->assertPlanFails(
                $unknownIdxSets,
                $app,
                new SchemaPolicy('neg-unknown-idx', $this->profile, $appADb, ['studio/only-indexer:tenant']),
                ['studio/only-indexer:tenant'],
                'unknown_index_target',
            );

            // 4d. T02v2-R1-02: Creating an index targeting foreign prefix via wrapTable -> foreign_prefix!
            $foreignPrefixIdxSets = new TaggedSchemaSets([
                $this->providerOf([new SchemaSet('studio/prefix-idx', 'tenant', SchemaScope::Tenant, $tmpDir.'/idxprefix', 1)]),
            ]);
            $this->assertPlanFails(
                $foreignPrefixIdxSets,
                $app,
                new SchemaPolicy('neg-prefix-idx', $this->profile, $appADb, ['studio/prefix-idx:tenant'], ownerPrefixes: $this->ownerPrefixes()),
                ['studio/prefix-idx:tenant'],
                'foreign_prefix',
            );

            // Confirm PG 17 catalog and journal remain 100% unchanged after all negative table/index injections.
            $afterIdxSnap = $compare->captureSnapshot('app_a');
            self::assertSame($beforeIdxSnap->catalogDigest, $afterIdxSnap->catalogDigest);
            self::assertSame($beforeIdxSnap->journal, $afterIdxSnap->journal);
        } finally {
            foreach ([$tmpDir.'/dup', $tmpDir.'/samefile', $tmpDir.'/owner', $tmpDir.'/alterer', $tmpDir.'/idxdup', $tmpDir.'/idxforeign', $tmpDir.'/idxprefix'] as $d) {
                foreach (glob($d.'/*') ?: [] as $f) {
                    unlink($f);
                }
                rmdir($d);
            }
            rmdir($tmpDir);
        }
    }

    /**
     * T02-R1-04: CLI binds to ProfileBootPlan (rejects cross-profile & lock mismatch), PlanSchema & ApplySchema
     * enforce two-way migration file inventory and prior-version SHA immutability before and under lock.
     */
    public function test_r2_release_binding_profile_lock_two_way_files_and_prior_version_immutability(): void
    {
        $app = $this->bootFreshApp();
        $appADb = $this->dbName($app, 'app_a');

        // 1. Cross-profile CLI attempt (e.g. --profile=store on cms boot or --profile=cms on store boot)
        $wrongProfile = $this->profile === 'store' ? 'cms' : 'store';
        $crossProc = $this->runArtisanSchema(['--mode=plan', '--profile='.$wrongProfile, '--connection=pgsql', '--database='.$appADb, '--json']);
        self::assertNotSame(0, $crossProc->getExitCode());
        $crossJson = json_decode($crossProc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('profile_mismatch', $crossJson['error']);

        // 2. Tampered schema-map copy (keeping profile/lock/sets/expectedCatalog, stripping intermediateCatalogs) -> CLI rejects BEFORE planning with schema_map_mismatch!
        $tmpDir = sys_get_temp_dir().'/t02-r104-'.bin2hex(random_bytes(4));
        mkdir($tmpDir.'/set', 0755, true);
        $strippedMap = $this->schemaMap;
        $strippedMap['profiles'][$this->profile]['connections']['app']['intermediateCatalogs'] = [];
        $strippedMapPath = $tmpDir.'/stripped-map.json';
        file_put_contents($strippedMapPath, json_encode($strippedMap, JSON_THROW_ON_ERROR));

        // Prepare prior-release maps for CLI --previous-map + --previous-map-sha256 probes (T02-R1-04 & T02-R1-07):
        $prevTamperedHashMap = $this->schemaMap;
        $prevTamperedHashMap['profiles'][$this->profile]['connections']['app']['migrationHashes']['2026_12_15_000020_create_dlv_tables'] = str_repeat('b', 64);
        $prevTamperedHashPath = $tmpDir.'/prev-hash-map.json';
        file_put_contents($prevTamperedHashPath, json_encode($prevTamperedHashMap, JSON_THROW_ON_ERROR));
        $prevTamperedHashSha = (string) hash_file('sha256', $prevTamperedHashPath);

        $prevIncompatMap = $this->schemaMap;
        $appExpKey = (string) $prevIncompatMap['profiles'][$this->profile]['connections']['app']['expectedCatalog'];
        $prevCatalogCopy = $prevIncompatMap['catalogBaselines'][$appExpKey];
        // Add a legacy column in prior release that is "dropped" in current release -> incompatible_schema_change via catalog-delta!
        $prevCatalogCopy['columns']['dlv_installations'][] = [
            'attname' => 'legacy_removed_col',
            'data_type' => 'text',
            'attnotnull' => false,
            'default_expr' => null,
        ];
        unset($prevCatalogCopy['catalogDigest']);
        $prevIncompatMap['profiles'][$this->profile]['connections']['app']['expectedCatalog'] = $prevCatalogCopy;
        $prevIncompatPath = $tmpDir.'/prev-incompat-map.json';
        file_put_contents($prevIncompatPath, json_encode($prevIncompatMap, JSON_THROW_ON_ERROR));
        $prevIncompatSha = (string) hash_file('sha256', $prevIncompatPath);

        $approvedMapPath = $app->basePath('profiles/schema-map.json');
        $approvedMapSha = (string) hash_file('sha256', $approvedMapPath);

        try {
            $strippedProc = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--map='.$strippedMapPath, '--json']);
            self::assertNotSame(0, $strippedProc->getExitCode());
            $strippedJson = json_decode($strippedProc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('schema_map_mismatch', $strippedJson['error']);

            // 2b. CLI --previous-map requires matching --previous-map-sha256 and enforces prior SHA immutability & catalog-delta!
            $noDigestProc = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--previous-map='.$approvedMapPath, '--json']);
            self::assertNotSame(0, $noDigestProc->getExitCode());
            self::assertSame('missing_previous_map_digest', json_decode($noDigestProc->getOutput(), true, flags: JSON_THROW_ON_ERROR)['error']);

            $badDigestProc = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--previous-map='.$approvedMapPath, '--previous-map-sha256='.str_repeat('0', 64), '--json']);
            self::assertNotSame(0, $badDigestProc->getExitCode());
            self::assertSame('previous_schema_map_mismatch', json_decode($badDigestProc->getOutput(), true, flags: JSON_THROW_ON_ERROR)['error']);

            $prevHashProc = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--previous-map='.$prevTamperedHashPath, '--previous-map-sha256='.$prevTamperedHashSha, '--json']);
            self::assertNotSame(0, $prevHashProc->getExitCode());
            self::assertSame('migration_hash_mismatch', json_decode($prevHashProc->getOutput(), true, flags: JSON_THROW_ON_ERROR)['error']);

            $prevDeltaProc = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--previous-map='.$prevIncompatPath, '--previous-map-sha256='.$prevIncompatSha, '--json']);
            self::assertNotSame(0, $prevDeltaProc->getExitCode());
            self::assertSame('incompatible_schema_change', json_decode($prevDeltaProc->getOutput(), true, flags: JSON_THROW_ON_ERROR)['error']);

            $prevCleanProc = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--previous-map='.$approvedMapPath, '--previous-map-sha256='.$approvedMapSha, '--json']);
            self::assertSame(0, $prevCleanProc->getExitCode(), $prevCleanProc->getOutput().$prevCleanProc->getErrorOutput());

            // 3. Two-way file inventory in PlanSchema (extra file & missing file)
            $v1File = $this->fixturesDir.'/studio-pickup-v1/2026_12_15_810010_create_cst_pickup_tables.php';
            copy($v1File, $tmpDir.'/set/2026_12_15_810010_create_cst_pickup_tables.php');
            $v1Sha = (string) hash_file('sha256', $v1File);

            $expectedSetMeta = [
                'studio/pickup:tenant' => [
                    'package' => 'studio/pickup',
                    'name' => 'tenant',
                    'version' => 1,
                    'scope' => 'tenant',
                    'lifecycle' => 'platform',
                    'prerequisiteSets' => [],
                    'migrations' => [
                        ['migration' => '2026_12_15_810010_create_cst_pickup_tables', 'sha256' => $v1Sha, 'tables' => ['cst_cities', 'cst_pickup_points']],
                    ],
                ],
            ];
            $customSets = new TaggedSchemaSets([
                $this->providerOf([new SchemaSet('studio/pickup', 'tenant', SchemaScope::Tenant, $tmpDir.'/set', 1)]),
            ]);

            // Extra rogue file -> unexpected_migration_file
            file_put_contents($tmpDir.'/set/2026_12_15_999999_extra.php', '<?php return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void {} };');
            $this->assertPlanFails(
                $customSets,
                $app,
                new SchemaPolicy('neg-extra-file', $this->profile, $appADb, ['studio/pickup:tenant'], trustedRoots: ['studio/pickup' => $tmpDir], expectedSets: $expectedSetMeta),
                ['studio/pickup:tenant'],
                'unexpected_migration_file',
            );
            unlink($tmpDir.'/set/2026_12_15_999999_extra.php');

            // Under-lock two-way check in ApplySchema: plan succeeds cleanly, THEN an extra file is dropped before ApplySchema runs!
            $this->resetDisposable($app, 'app_a');
            $toctouExpected = $this->cloneSnapshotWithExtraRelations(
                (new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class)))->captureSnapshot('app_a'),
                ['cst_cities', 'cst_pickup_points', 'cst_pickup_photos'],
            );
            $cleanPlan = (new PlanSchema(
                $customSets,
                $app['config'],
                $app->make('migrator'),
                new SchemaPolicy('under-lock', $this->profile, $appADb, ['studio/pickup:tenant'], trustedRoots: ['studio/pickup' => $tmpDir], expectedCatalog: $toctouExpected, expectedSets: $expectedSetMeta),
            ))->handle(['studio/pickup:tenant'], 'app_a');
            file_put_contents($tmpDir.'/set/2026_12_15_999998_toctou.php', '<?php return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void {} };');
            try {
                $cmp = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
                (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $cmp))->handle($cleanPlan);
                self::fail('Expected SchemaPlanException(unexpected_migration_file) under lock.');
            } catch (SchemaPlanException $e) {
                self::assertSame('unexpected_migration_file', $e->errorCode);
            }
            unlink($tmpDir.'/set/2026_12_15_999998_toctou.php');

            // Missing expected file -> missing_migration_file
            unlink($tmpDir.'/set/2026_12_15_810010_create_cst_pickup_tables.php');
            $this->assertPlanFails(
                $customSets,
                $app,
                new SchemaPolicy('neg-missing-file', $this->profile, $appADb, ['studio/pickup:tenant'], trustedRoots: ['studio/pickup' => $tmpDir], expectedSets: $expectedSetMeta),
                ['studio/pickup:tenant'],
                'missing_migration_file',
            );

            // Modified bytes of prior v1 migration in a v2 upgrade -> migration_hash_mismatch
            file_put_contents($tmpDir.'/set/2026_12_15_810010_create_cst_pickup_tables.php', file_get_contents($v1File)."\n// tampered v1\n");
            copy($this->fixturesDir.'/studio-pickup-v2/2026_12_15_810020_add_cst_district.php', $tmpDir.'/set/2026_12_15_810020_add_cst_district.php');
            $this->assertPlanFails(
                $customSets,
                $app,
                new SchemaPolicy('neg-v1-tamper', $this->profile, $appADb, ['studio/pickup:tenant'], frozenMigrationHashes: ['2026_12_15_810010_create_cst_pickup_tables' => $v1Sha]),
                ['studio/pickup:tenant'],
                'migration_hash_mismatch',
            );
        } finally {
            foreach (glob($tmpDir.'/set/*') ?: [] as $f) {
                unlink($f);
            }
            if (is_dir($tmpDir.'/set')) {
                rmdir($tmpDir.'/set');
            }
            foreach ([$strippedMapPath, $prevTamperedHashPath, $prevIncompatPath] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    }

    /**
     * T02-R1-07: PostgreSQL ALTER TABLE without optional COLUMN keyword, helper-method DDL,
     * and clean v1->v2 catalog-delta incompatibilities are rejected before DDL on preserved v1 data.
     */
    public function test_r2_incompatible_pg_forms_without_column_helpers_and_catalog_delta_blocked(): void
    {
        $studioV1Provider = $this->providerOf([
            new SchemaSet(
                package: self::STUDIO_PACKAGE,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: $this->fixturesDir.'/studio-pickup-v1',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['axiomasoft/packman-modules:tenant'],
            ),
        ]);
        $prereqBaseline = $this->captureCleanFixtureBaseline([], [['axiomasoft/packman-modules:tenant']]);
        $v1Baseline = $this->captureCleanFixtureBaseline([$studioV1Provider], [['axiomasoft/packman-modules:tenant'], [self::STUDIO_SET_ID]]);

        $app = $this->bootFreshApp([$studioV1Provider]);
        $app['config']->set('database.default', 'app_v1v2');
        $this->resetDisposable($app, 'app_v1v2');

        $setsV1 = ['axiomasoft/packman-modules:tenant', self::STUDIO_SET_ID];
        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
        $planV1 = (new PlanSchema(
            $app->make(SchemaSets::class),
            $app['config'],
            $app->make('migrator'),
            new SchemaPolicy('r107-v1', $this->profile, 't02_app_v1v2', $setsV1, ownerPrefixes: [self::STUDIO_PACKAGE => 'cst'], packageTablePrefixes: [self::STUDIO_PACKAGE => ['cst_']], expectedCatalog: $v1Baseline, intermediateCatalogs: [$this->prefixKeyOf($prereqBaseline) => $prereqBaseline]),
        ))->handle($setsV1, 'app_v1v2');
        $reportV1 = (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($planV1);
        $v1Snap = $reportV1->diff->snapshot;

        // Seed preserved v1 row
        $db = $app->make('db')->connection('app_v1v2');
        $instId = '11111111-1111-4111-8111-111111111111';
        $siteId = '22222222-2222-4222-8222-222222222222';
        $db->table('cst_cities')->insert(['installation_id' => $instId, 'site_id' => $siteId, 'id' => 'c1', 'locale' => 'ru', 'title' => 'Москва', 'version' => 1]);
        $db->table('cst_pickup_points')->insert(['installation_id' => $instId, 'site_id' => $siteId, 'id' => 'p1', 'locale' => 'ru', 'version' => 1, 'title' => 'Точка 1', 'address' => 'ул. 1', 'city_id' => 'c1', 'hours_text' => null]);

        $tmpDir = sys_get_temp_dir().'/t02-r107-'.bin2hex(random_bytes(4));
        $cases = [
            'drop_without_column' => [
                'expected' => 'incompatible_schema_change',
                'php' => "<?php\nuse Packman\\Schema\\Laravel\\PackmanMigration;\nreturn new class extends PackmanMigration { protected function hasTables(): bool { return false; } public function up(): void { \$this->db()->statement('ALTER TABLE cst_pickup_points DROP hours_text'); } };\n",
            ],
            'not_null_without_column' => [
                'expected' => 'incompatible_schema_change',
                'php' => "<?php\nuse Packman\\Schema\\Laravel\\PackmanMigration;\nreturn new class extends PackmanMigration { protected function hasTables(): bool { return false; } public function up(): void { \$this->db()->statement('ALTER TABLE cst_pickup_points ALTER hours_text SET NOT NULL'); } };\n",
            ],
            'helper_method_incompatible' => [
                'expected' => 'incompatible_schema_change',
                'php' => "<?php\nuse Packman\\Schema\\Laravel\\PackmanMigration;\nreturn new class extends PackmanMigration { protected function hasTables(): bool { return false; } public function up(): void { \$this->tighten(); } private function tighten(): void { \$this->db()->statement('ALTER TABLE cst_pickup_points ALTER hours_text SET NOT NULL'); } };\n",
            ],
            // T02-R1-07: repeated call to parameterized helper (1st call safe expansion, 2nd call incompatible NOT NULL!)
            'repeated_parameterized_helper' => [
                'expected' => 'incompatible_schema_change',
                'php' => "<?php\nuse Packman\\Schema\\Laravel\\PackmanMigration;\nreturn new class extends PackmanMigration { protected function hasTables(): bool { return false; } public function up(): void { \$this->runSql('ALTER TABLE cst_pickup_points ADD COLUMN district text NULL'); \$this->runSql('ALTER TABLE cst_pickup_points ALTER hours_text SET NOT NULL'); } private function runSql(string \$sql): void { \$this->db()->statement(\$sql); } };\n",
            ],
            // T02-R1-07: recursive helper MUST NOT be silently ignored -> unconfirmed_ddl_effect!
            'recursive_helper_rejected' => [
                'expected' => 'unconfirmed_ddl_effect',
                'php' => "<?php\nuse Packman\\Schema\\Laravel\\PackmanMigration;\nreturn new class extends PackmanMigration { protected function hasTables(): bool { return false; } public function up(): void { \$this->loop('ALTER TABLE cst_pickup_points ADD COLUMN district text NULL'); } private function loop(string \$sql): void { \$this->db()->statement(\$sql); \$this->loop(\$sql); } };\n",
            ],
        ];

        try {
            foreach ($cases as $name => $spec) {
                $caseDir = $tmpDir.'/'.$name;
                mkdir($caseDir, 0755, true);
                copy($this->fixturesDir.'/studio-pickup-v1/2026_12_15_810010_create_cst_pickup_tables.php', $caseDir.'/2026_12_15_810010_create_cst_pickup_tables.php');
                file_put_contents($caseDir.'/2026_12_15_810020_bad_v2.php', $spec['php']);

                $badSets = new TaggedSchemaSets([
                    $this->providerOf([
                        $app->make(SchemaSets::class)->get('axiomasoft/packman-modules:tenant'),
                        new SchemaSet(self::STUDIO_PACKAGE, 'tenant', SchemaScope::Tenant, $caseDir, 2, ['pgsql'], SchemaLifecycle::Module, prerequisiteSets: ['axiomasoft/packman-modules:tenant']),
                    ]),
                ]);
                $planner = new PlanSchema(
                    $badSets,
                    $app['config'],
                    $app->make('migrator'),
                    new SchemaPolicy("neg-{$name}", $this->profile, 't02_app_v1v2', $setsV1, ownerPrefixes: [self::STUDIO_PACKAGE => 'cst'], frozenMigrationHashes: $planV1->migrationHashes(), packageTablePrefixes: [self::STUDIO_PACKAGE => ['cst_']], previousCatalog: $v1Snap, enforceCompatibleExpansionOnly: true),
                );
                try {
                    $planner->handle($setsV1, 'app_v1v2');
                    self::fail("Expected SchemaPlanException({$spec['expected']}) for {$name}.");
                } catch (SchemaPlanException $e) {
                    self::assertSame($spec['expected'], $e->errorCode, "Wrong error code for {$name}: {$e->getMessage()}");
                }
            }

            // Catalog-delta check: even if migration had no static issue, an expectedCatalog dropping hours_text or making it NOT NULL is rejected!
            $badExpectedArr = $v1Snap->normalizedStructure();
            foreach ($badExpectedArr['columns']['cst_pickup_points'] as &$col) {
                if ($col['attname'] === 'hours_text') {
                    $col['attnotnull'] = true;
                }
            }
            unset($col);
            $badExpectedSnap = SchemaCatalogSnapshot::fromNormalizedArray($badExpectedArr, 'app_v1v2', 't02_app_v1v2', 'public');
            try {
                (new PlanSchema(
                    $app->make(SchemaSets::class),
                    $app['config'],
                    $app->make('migrator'),
                    new SchemaPolicy('neg-delta', $this->profile, 't02_app_v1v2', $setsV1, previousCatalog: $v1Snap, expectedCatalog: $badExpectedSnap, enforceCompatibleExpansionOnly: true),
                ))->handle($setsV1, 'app_v1v2');
                self::fail('Expected SchemaPlanException(incompatible_schema_change) from catalog delta check.');
            } catch (SchemaPlanException $e) {
                self::assertSame('incompatible_schema_change', $e->errorCode);
            }

            // Confirm preserved v1 data is 100% untouched!
            $row = $db->table('cst_pickup_points')->where('id', 'p1')->first();
            self::assertNotNull($row);
            self::assertNull($row->hours_text);
            self::assertSame($v1Snap->catalogDigest, $compare->captureSnapshot('app_v1v2')->catalogDigest);
        } finally {
            foreach (array_keys($cases) as $name) {
                $caseDir = $tmpDir.'/'.$name;
                if (is_dir($caseDir)) {
                    foreach (glob($caseDir.'/*') ?: [] as $f) {
                        unlink($f);
                    }
                    rmdir($caseDir);
                }
            }
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    }

    public function test_studio_pickup_v1_to_v2_compatible_upgrade_matches_clean_v2_and_supports_old_code(): void
    {
        $studioV1Provider = $this->providerOf([
            new SchemaSet(
                package: self::STUDIO_PACKAGE,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: $this->fixturesDir.'/studio-pickup-v1',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['axiomasoft/packman-modules:tenant'],
            ),
        ]);
        $studioV2Provider = $this->providerOf([
            new SchemaSet(
                package: self::STUDIO_PACKAGE,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: $this->fixturesDir.'/studio-pickup-v2',
                version: 2,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['axiomasoft/packman-modules:tenant'],
            ),
        ]);

        $prereqBaseline = $this->captureCleanFixtureBaseline([], [['axiomasoft/packman-modules:tenant']]);
        $prereqInter = [$this->prefixKeyOf($prereqBaseline) => $prereqBaseline];
        $v1Baseline = $this->captureCleanFixtureBaseline([$studioV1Provider], [['axiomasoft/packman-modules:tenant'], [self::STUDIO_SET_ID]]);
        $v2Baseline = $this->captureCleanFixtureBaseline([$studioV2Provider], [['axiomasoft/packman-modules:tenant'], [self::STUDIO_SET_ID]]);

        // 1. Install Studio Pickup v1 on t02_app_v1v2 and insert old v1 records
        $appV1 = $this->bootFreshApp([$studioV1Provider]);
        $appV1['config']->set('database.default', 'app_v1v2');
        $this->resetDisposable($appV1, 'app_v1v2');

        $setsV1V2 = ['axiomasoft/packman-modules:tenant', self::STUDIO_SET_ID];
        $compareV1 = new CompareSchema($appV1->make('db'), $appV1->make(SchemaMigrator::class));
        $planV1 = (new PlanSchema(
            $appV1->make(SchemaSets::class),
            $appV1['config'],
            $appV1->make('migrator'),
            new SchemaPolicy('pickup-v1', $this->profile, 't02_app_v1v2', $setsV1V2, ownerPrefixes: [self::STUDIO_PACKAGE => 'cst'], packageTablePrefixes: [self::STUDIO_PACKAGE => ['cst_']], expectedCatalog: $v1Baseline, intermediateCatalogs: $prereqInter),
        ))->handle($setsV1V2, 'app_v1v2');
        $reportV1 = (new ApplySchema($appV1->make('db'), $appV1->make(SchemaMigrator::class), $compareV1))->handle($planV1);
        self::assertTrue($reportV1->diff->matches);

        $dbV1V2 = $appV1->make('db')->connection('app_v1v2');
        $instId = '11111111-1111-4111-8111-111111111111';
        $siteId = '22222222-2222-4222-8222-222222222222';
        $dbV1V2->table('cst_cities')->insert([
            'installation_id' => $instId,
            'site_id' => $siteId,
            'id' => 'c1',
            'locale' => 'ru',
            'title' => 'Москва',
            'version' => 1,
        ]);
        $dbV1V2->table('cst_pickup_points')->insert([
            'installation_id' => $instId,
            'site_id' => $siteId,
            'id' => 'p1',
            'locale' => 'ru',
            'version' => 1,
            'title' => 'Пункт на площади',
            'address' => 'Тестовая площадь, 1',
            'city_id' => 'c1',
            'hours_text' => '09:00-21:00',
        ]);

        // 2. Upgrade t02_app_v1v2 to Studio Pickup v2 (with previousCatalog + expectedCatalog delta validation!)
        $appV2 = $this->bootFreshApp([$studioV2Provider]);
        $appV2['config']->set('database.default', 'app_v1v2');
        $compareV2 = new CompareSchema($appV2->make('db'), $appV2->make(SchemaMigrator::class));
        $planV2Upgrade = (new PlanSchema(
            $appV2->make(SchemaSets::class),
            $appV2['config'],
            $appV2->make('migrator'),
            new SchemaPolicy(
                'pickup-v2-upgrade',
                $this->profile,
                't02_app_v1v2',
                $setsV1V2,
                ownerPrefixes: [self::STUDIO_PACKAGE => 'cst'],
                frozenMigrationHashes: $planV1->migrationHashes(),
                packageTablePrefixes: [self::STUDIO_PACKAGE => ['cst_']],
                expectedCatalog: $v2Baseline,
                previousCatalog: $reportV1->diff->snapshot,
                intermediateCatalogs: $prereqInter,
            ),
        ))->handle($setsV1V2, 'app_v1v2');
        $upgradeReport = (new ApplySchema($appV2->make('db'), $appV2->make(SchemaMigrator::class), $compareV2))->handle($planV2Upgrade);
        self::assertSame(['2026_12_15_810020_add_cst_district'], $upgradeReport->applied);
        self::assertTrue($upgradeReport->diff->matches);

        // Verify separate column ownership claim in mod_records for `cst_pickup_points.district`!
        $colClaims = array_values(array_filter(
            $upgradeReport->diff->snapshot->moduleRecords,
            static fn (array $r): bool => $r['module_name'] === self::STUDIO_PACKAGE && $r['record_type'] === 'column' && $r['reference'] === 'cst_pickup_points.district',
        ));
        self::assertCount(1, $colClaims, 'Upgrade must register a separate column claim for cst_pickup_points.district');

        // Verify OLD v1 reader & writer still work cleanly on v2 schema (district remains nullable)
        $dbUpgraded = $appV2->make('db')->connection('app_v1v2');
        $existing = $dbUpgraded->table('cst_pickup_points')
            ->select(['id', 'locale', 'version', 'title', 'address', 'city_id', 'district'])
            ->where('id', 'p1')
            ->first();
        self::assertNotNull($existing);
        self::assertNull($existing->district);
        self::assertSame('Пункт на площади', $existing->title);

        $updated = $dbUpgraded->table('cst_pickup_points')
            ->where('installation_id', $instId)->where('site_id', $siteId)->where('id', 'p1')->where('locale', 'ru')->where('version', 1)
            ->update(['title' => 'Пункт на площади (v1 edit)', 'version' => 2]);
        self::assertSame(1, $updated);
        $dbUpgraded->table('cst_pickup_points')->insert([
            'installation_id' => $instId,
            'site_id' => $siteId,
            'id' => 'p2',
            'locale' => 'ru',
            'version' => 1,
            'title' => 'Старый писатель v1',
            'address' => 'Улица 2',
            'city_id' => 'c1',
        ]);

        // 3. Clean v2 install on t02_app_v2clean and verify catalog structure matches v1->v2 upgrade!
        $appClean = $this->bootFreshApp([$studioV2Provider]);
        $appClean['config']->set('database.default', 'app_v2clean');
        $this->resetDisposable($appClean, 'app_v2clean');
        $compareClean = new CompareSchema($appClean->make('db'), $appClean->make(SchemaMigrator::class));
        $planCleanV2 = (new PlanSchema(
            $appClean->make(SchemaSets::class),
            $appClean['config'],
            $appClean->make('migrator'),
            new SchemaPolicy('pickup-v2-clean', $this->profile, 't02_app_v2clean', $setsV1V2, ownerPrefixes: [self::STUDIO_PACKAGE => 'cst'], packageTablePrefixes: [self::STUDIO_PACKAGE => ['cst_']], expectedCatalog: $v2Baseline, intermediateCatalogs: $prereqInter),
        ))->handle($setsV1V2, 'app_v2clean');
        $cleanReport = (new ApplySchema($appClean->make('db'), $appClean->make(SchemaMigrator::class), $compareClean))->handle($planCleanV2);
        self::assertTrue($cleanReport->diff->matches);

        $v1v2VsClean = $compareClean->compareSnapshots($upgradeReport->diff->snapshot, $cleanReport->diff->snapshot, $planCleanV2);
        self::assertTrue(
            $v1v2VsClean->matches,
            'v1->v2 upgrade catalog must match clean v2 install: '.json_encode($v1v2VsClean->toArray()),
        );
        self::assertSame($cleanReport->diff->actualDigest, $upgradeReport->diff->actualDigest);
    }

    /**
     * T02-R1-08: Runs standalone `php artisan flexcms:schema --mode=plan|compare|apply` as separate OS processes
     * from the built profile without any test registration or manually injected baseline.
     */
    public function test_single_host_cli_command_plan_compare_apply(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'app_a');
        $appADb = $this->dbName($app, 'app_a');

        // 1. Standalone process: --mode=plan
        $pPlan = $this->runArtisanSchema(['--mode=plan', '--connection=pgsql', '--database='.$appADb, '--json']);
        self::assertSame(0, $pPlan->getExitCode(), $pPlan->getOutput().$pPlan->getErrorOutput());
        $planJson = json_decode($pPlan->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->profile, $planJson['profile']);

        // 2. Standalone process: --mode=compare (before apply -> exit 1, state=before_clean)
        $pCmpBefore = $this->runArtisanSchema(['--mode=compare', '--connection=pgsql', '--database='.$appADb, '--json']);
        self::assertSame(1, $pCmpBefore->getExitCode(), $pCmpBefore->getOutput().$pCmpBefore->getErrorOutput());
        $cmpBefore = json_decode($pCmpBefore->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SchemaDiff::STATE_BEFORE_CLEAN, $cmpBefore['state']);
        self::assertNotNull($cmpBefore['expectedDigest']);

        // 3. Standalone process: --mode=apply
        $pApply = $this->runArtisanSchema(['--mode=apply', '--connection=pgsql', '--database='.$appADb, '--json']);
        self::assertSame(0, $pApply->getExitCode(), $pApply->getOutput().$pApply->getErrorOutput());
        $applyJson = json_decode($pApply->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($applyJson['applied']);
        self::assertTrue($applyJson['diff']['matches']);
        self::assertNotNull($applyJson['diff']['expectedDigest']);
        self::assertSame($applyJson['diff']['expectedDigest'], $applyJson['diff']['actualDigest']);

        // 4. Standalone process: --mode=compare (after apply -> exit 0, matches=true, state=applied_clean, snapshot serialized)
        $pCmpAfter = $this->runArtisanSchema(['--mode=compare', '--connection=pgsql', '--database='.$appADb, '--json']);
        self::assertSame(0, $pCmpAfter->getExitCode(), $pCmpAfter->getOutput().$pCmpAfter->getErrorOutput());
        $cmpAfter = json_decode($pCmpAfter->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($cmpAfter['matches']);
        self::assertSame(SchemaDiff::STATE_APPLIED_CLEAN, $cmpAfter['state']);
        self::assertNotNull($cmpAfter['expectedDigest']);
        self::assertSame($cmpAfter['expectedDigest'], $cmpAfter['actualDigest']);
        self::assertArrayHasKey('snapshot', $cmpAfter);
        self::assertArrayHasKey('relations', $cmpAfter['snapshot']);
    }

    /** @param list<string> $setIds */
    private function assertPlanFails(
        SchemaSets $sets,
        Application $app,
        SchemaPolicy $policy,
        array $setIds,
        string $expectedCode,
        bool $moduleBoundaryAvailable = true,
    ): void {
        $planner = new PlanSchema(
            sets: $sets,
            config: $app['config'],
            migrator: $app->make('migrator'),
            policy: $policy,
            moduleBoundaryAvailable: $moduleBoundaryAvailable,
        );
        try {
            $planner->handle($setIds, 'app_a');
            self::fail("Expected SchemaPlanException({$expectedCode}) to be thrown.");
        } catch (SchemaPlanException $e) {
            self::assertSame($expectedCode, $e->errorCode, "Unexpected errorCode for {$expectedCode}: {$e->getMessage()}");
        }
    }
}
