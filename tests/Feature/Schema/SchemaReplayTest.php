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
use FlexCMS\Delivery\Schema\SchemaDiff;
use FlexCMS\Delivery\Schema\SchemaExecutionHooks;
use FlexCMS\Delivery\Schema\SchemaPolicy;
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

require_once dirname(__DIR__, 3).'/packages/delivery/src/Schema/autoload.php';

final class SchemaReplayTest extends TestCase
{
    private const string STUDIO_PACKAGE = 'studio/pickup';
    private const string STUDIO_SET_ID = 'studio/pickup:tenant';

    private string $profile;
    private string $repoRoot;
    private string $fixturesDir;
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
        $mapPath = $this->repoRoot.'/profiles/schema-map.json';
        self::assertFileExists($mapPath);
        $this->schemaMap = json_decode((string) file_get_contents($mapPath), true, flags: JSON_THROW_ON_ERROR);
        $this->guard = DisposableDatabaseGuard::fromEnvironment();
    }

    protected function tearDown(): void
    {
        while ($this->bootedApps > 0) {
            restore_error_handler();
            restore_exception_handler();
            --$this->bootedApps;
        }
        parent::tearDown();
    }

    /**
     * Boots a fresh isolated Laravel Application instance configured for the T02 disposable PG17 stand.
     *
     * @param  list<SchemaSetProvider>  $extraProviders
     */
    private function bootFreshApp(array $extraProviders = [], bool $registerDelivery = true): Application
    {
        /** @var Application $app */
        $app = require getcwd().'/bootstrap/app.php';
        if ($registerDelivery) {
            $app->register(DeliverySchemaServiceProvider::class);
        }
        $app->booting(static function () use ($app, $extraProviders): void {
            foreach ($extraProviders as $idx => $provider) {
                $key = 't02.extra_schema_provider.'.$idx;
                $app->instance($key, $provider);
                $app->tag([$key], SchemaSetProvider::class);
            }
        });
        $app->make(Kernel::class)->bootstrap();
        ++$this->bootedApps;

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
        return new class($sets) implements SchemaSetProvider {
            /** @param list<SchemaSet> $sets */
            public function __construct(private readonly array $sets) {}
            public function sets(): array { return $this->sets; }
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

    public function testDisposableDatabaseGuardBlocksUnsafeResetWithoutTouchingState(): void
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

    public function testAutoLoadDisabledOnHostBootAndRejectedByNegativeFixture(): void
    {
        $app = $this->bootFreshApp();
        self::assertFalse(SchemaMigrationGuard::shouldAutoLoad($app));
        self::assertSame([], $app->make('migrator')->paths());

        // Negative fixture 1: explicit auto_load_migrations = true config
        /** @var array<string, mixed> $badFixture */
        $badFixture = require $this->fixturesDir.'/negative/auto-load-config.php';
        $badConfig = new ConfigRepository($badFixture);
        self::assertTrue(SchemaMigrationGuard::isEnabled($badConfig));

        $policy = new SchemaPolicy(
            releaseId: 't02-neg-autoload',
            profile: $this->profile,
            expectedDatabase: $this->dbName($app, 'app_a'),
            allowedSetIds: $this->appAllowedSets(),
        );
        $planner = new PlanSchema($app->make(SchemaSets::class), $badConfig, $app->make('migrator'), $policy);
        try {
            $planner->handle($this->appAllowedSets(), 'app_a');
            self::fail('Expected SchemaPlanException(auto_load_enabled).');
        } catch (SchemaPlanException $e) {
            self::assertSame('auto_load_enabled', $e->errorCode);
        }

        // Negative fixture 2: a provider secretly registered a path into Laravel Migrator even when config=false
        $migrator = $app->make('migrator');
        $migrator->path($this->fixturesDir.'/studio-pickup-v1');
        $planner2 = new PlanSchema($app->make(SchemaSets::class), $app['config'], $migrator, $policy);
        try {
            $planner2->handle($this->appAllowedSets(), 'app_a');
            self::fail('Expected SchemaPlanException(auto_load_paths_present).');
        } catch (SchemaPlanException $e) {
            self::assertSame('auto_load_paths_present', $e->errorCode);
        }
    }

    public function testPlanSchemaValidatesGraphRealpathHashesPrefixesAndMedFilesSample(): void
    {
        $app = $this->bootFreshApp();
        $allowed = $this->appAllowedSets();
        $policy = new SchemaPolicy(
            releaseId: 't02-plan-check',
            profile: $this->profile,
            expectedDatabase: $this->dbName($app, 'app_a'),
            allowedSetIds: $allowed,
            ownerPrefixes: $this->ownerPrefixes(),
            frozenMigrationHashes: $this->appHashes(),
            packageTablePrefixes: $this->packageTablePrefixes(),
        );
        $planner = new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $policy);
        $plan1 = $planner->handle($allowed, 'app_a');
        $plan2 = $planner->handle(array_reverse($allowed), 'app_a');

        self::assertSame($plan1->planDigest, $plan2->planDigest);
        self::assertSame([], $plan1->compatibilityIssues);

        // Verify med_files physical name control sample (no implicit pmn_ prefix)
        $medFiles = array_values(array_filter(
            $plan1->migrations,
            static fn (array $m): bool => $m['migration'] === '2026_10_01_100010_create_med_files',
        ));
        self::assertCount(1, $medFiles);
        self::assertTrue($medFiles[0]['hasTablesFalse']);
        self::assertSame(['med_files'], $medFiles[0]['tables']);
        self::assertSame('axiomasoft/corex-media', $medFiles[0]['owner']);

        // Verify profile isolation: CMS has zero commerz sets; neither profile has tenant-cloud
        $setIdsInPlan = array_values(array_unique(array_column($plan1->migrations, 'setId')));
        self::assertNotContains('axiomasoft/corex-access:tenant-cloud', $setIdsInPlan);
        if ($this->profile !== 'store') {
            foreach ($setIdsInPlan as $sid) {
                self::assertStringNotContainsString('commerz', $sid);
            }
        } else {
            self::assertContains('axiomasoft/commerz-sales:commerz-sales', $setIdsInPlan);
        }

        // Verify group ordering: Central Platform -> Tenant Platform -> Tenant Module
        $groupOrder = array_map(static fn (array $g): string => $g['scope'].':'.$g['lifecycle'], $plan1->groups);
        self::assertSame(['central:platform', 'tenant:platform', 'tenant:module'], $groupOrder);
    }

    public function testPlanSchemaNegativeBoundaryInjectionsLeaveDatabaseUnchanged(): void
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

        // 4. Disallowed set / unknown owner (e.g. commerz in CMS or unlisted set)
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

        // 6. Prerequisite cycle (distinct filenames so cycle validator triggers)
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

    public function testControlAndAppIsolatedApplyReplayAndIdempotentRepeat(): void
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

        // 1. Apply control Dedicated set on control cluster
        $controlPolicy = new SchemaPolicy(
            releaseId: 't02-control',
            profile: $this->profile,
            expectedDatabase: $this->dbName($app, 'control'),
            allowedSetIds: [DeliverySchemaSets::CONTROL_SET_ID],
            frozenMigrationHashes: $this->profileSpec()['connections']['control']['migrationHashes'],
        );
        $controlPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $controlPolicy))
            ->handle([DeliverySchemaSets::CONTROL_SET_ID], 'control');

        $preControlDiff = $compare->handle($controlPlan);
        self::assertSame(SchemaDiff::STATE_BEFORE_CLEAN, $preControlDiff->state);

        $controlReport = $apply->handle($controlPlan);
        self::assertSame(['2026_12_15_000010_install_corex_scope_control'], $controlReport->applied);
        self::assertTrue($controlReport->diff->matches);
        self::assertSame(
            ['corex_provider_observations', 'corex_scope_routes', 'corex_scope_tickets'],
            $controlReport->diff->snapshot->schemaTables(),
        );
        // Verify single PID and single xact for control DDL + journal
        $ctrlTrace = $controlReport->groupTraces[0];
        self::assertSame($ctrlTrace['pidBefore'], $ctrlTrace['pidDdl']);
        self::assertSame($ctrlTrace['pidBefore'], $ctrlTrace['pidJournal']);
        self::assertSame($ctrlTrace['xactBefore'], $ctrlTrace['xactDdl']);
        self::assertSame($ctrlTrace['xactBefore'], $ctrlTrace['xactJournal']);

        // Idempotent repeat on control: ZERO new DDL
        $controlRepeat = $apply->handle($controlPlan);
        self::assertSame([], $controlRepeat->applied);
        self::assertSame(0, $controlRepeat->groupTraces[0]['ddlCount']);
        self::assertSame($controlReport->diff->actualDigest, $controlRepeat->diff->actualDigest);

        // 2. Apply full profile (Central Platform, Tenant Platform, Tenant Module) on app_a (same active $app!)
        $allowedApp = $this->appAllowedSets();
        $appPolicy = new SchemaPolicy(
            releaseId: 't02-app-a',
            profile: $this->profile,
            expectedDatabase: $this->dbName($app, 'app_a'),
            allowedSetIds: $allowedApp,
            ownerPrefixes: $this->ownerPrefixes(),
            frozenMigrationHashes: $this->appHashes(),
            packageTablePrefixes: $this->packageTablePrefixes(),
        );
        $appPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $appPolicy))
            ->handle($allowedApp, 'app_a');

        $appReport = $apply->handle($appPlan);
        self::assertCount(count($appPlan->migrations), $appReport->applied);
        self::assertTrue($appReport->diff->matches);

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

        // Verify single PID and single xact for EVERY group on app_a (N02)
        foreach ($appReport->groupTraces as $trace) {
            self::assertSame($trace['pidBefore'], $trace['pidDdl'], "PID mismatch on group {$trace['group']}");
            self::assertSame($trace['pidBefore'], $trace['pidJournal'], "Journal PID mismatch on group {$trace['group']}");
            self::assertSame($trace['xactBefore'], $trace['xactDdl'], "Xact mismatch on group {$trace['group']}");
            self::assertSame($trace['xactBefore'], $trace['xactJournal'], "Journal xact mismatch on group {$trace['group']}");
            self::assertGreaterThan(0, $trace['ddlCount']);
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
        $rcPolicy = new SchemaPolicy('t02-rc', $this->profile, $this->dbName($app, 'replay_control'), [DeliverySchemaSets::CONTROL_SET_ID]);
        $rcPlan = (new PlanSchema($replayControlApp->make(SchemaSets::class), $replayControlApp['config'], $replayControlApp->make('migrator'), $rcPolicy))
            ->handle([DeliverySchemaSets::CONTROL_SET_ID], 'control');
        $rcReport = (new ApplySchema($replayControlApp->make('db'), $replayControlApp->make(SchemaMigrator::class), $rcCompare))->handle($rcPlan);
        $ctrlReplayDiff = $rcCompare->compareSnapshots($controlReport->diff->snapshot, $rcReport->diff->snapshot, $controlPlan);
        self::assertTrue($ctrlReplayDiff->matches);
        self::assertSame($rcReport->diff->actualDigest, $controlReport->diff->actualDigest);

        // 4. N02 Independent Replay on clean replay_app DB using fresh app instance (so AzGuard StorageRegistry binds cleanly!)
        $replayApp = $this->bootFreshApp();
        $replayApp['config']->set('database.default', 'replay_app');
        $replayCompare = new CompareSchema($replayApp->make('db'), $replayApp->make(SchemaMigrator::class));
        $replayPolicy = new SchemaPolicy(
            releaseId: 't02-replay-app',
            profile: $this->profile,
            expectedDatabase: $this->dbName($replayApp, 'replay_app'),
            allowedSetIds: $allowedApp,
            ownerPrefixes: $this->ownerPrefixes(),
            frozenMigrationHashes: $this->appHashes(),
            packageTablePrefixes: $this->packageTablePrefixes(),
        );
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

        // Write P4 evidence snapshots if T02_EVIDENCE_DIR is set
        $evidenceDir = getenv('T02_EVIDENCE_DIR');
        if (is_string($evidenceDir) && $evidenceDir !== '' && is_dir($evidenceDir)) {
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
                "# COMMAND: SchemaReplayTest::testControlAndAppIsolatedApplyReplayAndIdempotentRepeat\n"
                ."# ENV: APP_ENV=testing PROFILE={$this->profile} DB_APP={$appReport->database} DB_CONTROL={$controlReport->database}\n"
                ."# EXIT_CODE: 0\n"
                ."-- CONTROL SQL (no data) --\n".implode("\n", $controlReport->sqlLog)."\n"
                ."-- APP SQL (no data) --\n".implode("\n", $appReport->sqlLog)."\n",
            );
        }
    }

    public function testSecondDatabaseDoesNotAcceptFirstDatabaseJournal(): void
    {
        $appA = $this->bootFreshApp();
        $this->resetDisposable($appA, 'app_a');
        $this->resetDisposable($appA, 'app_b');

        $subset = [
            'axiomasoft/packman-modules:tenant',
            'flexcms/delivery:tenant',
            'axiomasoft/corex-media:tenant',
        ];
        $policyA = new SchemaPolicy('t02-db-a', $this->profile, $this->dbName($appA, 'app_a'), $subset);
        $planA = (new PlanSchema($appA->make(SchemaSets::class), $appA['config'], $appA->make('migrator'), $policyA))
            ->handle($subset, 'app_a');
        $compareA = new CompareSchema($appA->make('db'), $appA->make(SchemaMigrator::class));
        $reportA = (new ApplySchema($appA->make('db'), $appA->make(SchemaMigrator::class), $compareA))->handle($planA);
        self::assertTrue($reportA->diff->matches);

        // Negative injection: try to apply planA (built for t02_app_a) when connection 'app_a' actually points to t02_app_b!
        $appTampered = $this->bootFreshApp();
        $appTampered['config']->set('database.connections.app_a.host', (string) (getenv('T02_PG_APP_B_HOST') ?: 't02-pg-app-b'));
        $appTampered['config']->set('database.connections.app_a.database', $this->dbName($appTampered, 'app_b'));
        $appTampered->make('db')->purge('app_a');
        $tamperedCompare = new CompareSchema($appTampered->make('db'), $appTampered->make(SchemaMigrator::class));
        try {
            (new ApplySchema($appTampered->make('db'), $appTampered->make(SchemaMigrator::class), $tamperedCompare))->handle($planA);
            self::fail('Expected SchemaSplitConnectionException(foreign_database) when targeting app_b with app_a plan.');
        } catch (SchemaSplitConnectionException $e) {
            self::assertSame('foreign_database', $e->errorCode);
        }

        // Verify app_b is still completely empty and does NOT inherit app_a's migrations journal!
        $appB = $this->bootFreshApp();
        $appB['config']->set('database.default', 'app_b');
        $policyB = new SchemaPolicy('t02-db-b', $this->profile, $this->dbName($appB, 'app_b'), $subset);
        $planB = (new PlanSchema($appB->make(SchemaSets::class), $appB['config'], $appB->make('migrator'), $policyB))
            ->handle($subset, 'app_b');
        $compareB = new CompareSchema($appB->make('db'), $appB->make(SchemaMigrator::class));
        $preDiffB = $compareB->handle($planB);
        self::assertSame(SchemaDiff::STATE_BEFORE_CLEAN, $preDiffB->state);
        self::assertSame([], $preDiffB->journalApplied);
        self::assertCount(count($planB->migrations), $preDiffB->journalPending);

        // Applying on app_b runs ALL migrations fresh and reaches identical catalog digest as app_a!
        $reportB = (new ApplySchema($appB->make('db'), $appB->make(SchemaMigrator::class), $compareB))->handle($planB);
        self::assertCount(count($planB->migrations), $reportB->applied);
        self::assertSame($reportA->diff->actualDigest, $reportB->diff->actualDigest);
    }

    public function testConcurrentTwoProcessApplySerializesWithRealLockOverlap(): void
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

        $p1 = new Process([PHP_BINARY, $worker], getcwd(), $baseEnv + [
            'T02_HOLD_MS' => '5000',
            'T02_SIGNAL_FILE' => $signalFile,
            'T02_RELEASE_FILE' => $releaseFile,
        ]);
        $p2 = new Process([PHP_BINARY, $worker], getcwd(), $baseEnv + [
            'T02_HOLD_MS' => '0',
            'T02_SIGNAL_FILE' => '',
            'T02_RELEASE_FILE' => '',
        ]);

        try {
            $p1->start();

            // Wait until Process 1 actually holds the PostgreSQL advisory xact lock!
            $deadline = microtime(true) + 10.0;
            while (! is_file($signalFile) && microtime(true) < $deadline) {
                usleep(20_000);
            }
            self::assertFileExists($signalFile, 'Process 1 did not acquire lock in time: '.$p1->getErrorOutput());
            $p1Info = json_decode((string) file_get_contents($signalFile), true, flags: JSON_THROW_ON_ERROR);
            $p1Pid = (int) $p1Info['pid'];

            // Start Process 2 while Process 1 holds the advisory xact lock!
            $p2->start();

            // 3rd observer connection checks pg_stat_activity + pg_blocking_pids() for real lock overlap!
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

            // Release Process 1 after observing real contention!
            file_put_contents($releaseFile, 'go');

            $p1->wait();
            $p2->wait();

            self::assertSame(0, $p1->getExitCode(), 'Process 1 failed: '.$p1->getErrorOutput());
            self::assertSame(0, $p2->getExitCode(), 'Process 2 failed: '.$p2->getErrorOutput());

            $r1 = json_decode($p1->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $r2 = json_decode($p2->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            // Prove real overlap: distinct PIDs, PG advisory blocker observed, and Process 2 lockWaitMs > 0!
            $p2Pid = (int) $r2['groupTraces'][0]['pidBefore'];
            self::assertNotSame($p1Pid, $p2Pid);
            self::assertSame($p2Pid, $observedWaiterPid, 'Observer must see Process 2 waiting on PG advisory lock');
            self::assertContains($p1Pid, $observedBlockers, 'Observer must confirm Process 1 blocks Process 2');
            self::assertGreaterThan(0.0, (float) $r2['groupTraces'][0]['lockWaitMs']);

            // Exactly ONE process ran DDL; the second ran ZERO DDL and returned already-applied!
            self::assertGreaterThan(0, count($r1['applied']));
            self::assertSame([], $r2['applied']);
            foreach ($r2['groupTraces'] as $trace) {
                self::assertSame(0, $trace['ddlCount']);
            }
            self::assertSame($r1['diff']['actualDigest'], $r2['diff']['actualDigest']);
            self::assertSame([], $r2['diff']['journalDuplicates']);

            // Also test lock_timeout negative injection while an independent connection holds the host advisory lock!
            $blockerDb = $app->make('db')->connection('app_a');
            $subset = ['axiomasoft/packman-modules:tenant', 'flexcms/delivery:tenant'];
            $shortPolicy = new SchemaPolicy('t02-timeout', $this->profile, $appADb, $subset, lockTimeoutMs: 150);
            $shortPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), $shortPolicy))
                ->handle($subset, 'app_a');

            // Hold the exact advisory xact lock in an outer transaction on a separate connection
            $blockerApp = $this->bootFreshApp();
            $blockerConn = $blockerApp->make('db')->connection('app_a');
            $exactKey = crc32("flexcms:schema:app_a:{$appADb}");
            if ($exactKey > 2_147_483_647) {
                $exactKey -= 4_294_967_296;
            }
            $blockerConn->beginTransaction();
            try {
                $blockerConn->selectOne('SELECT pg_advisory_xact_lock(?, ?)', [$shortPlan->advisoryLockNamespace, $exactKey], false);
                $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
                try {
                    (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($shortPlan);
                    self::fail('Expected SchemaLockTimeoutException(lock_timeout) when competing runner holds lock.');
                } catch (SchemaLockTimeoutException $e) {
                    self::assertSame('lock_timeout', $e->errorCode);
                }
            } finally {
                $blockerConn->rollBack();
            }

            $evidenceDir = getenv('T02_EVIDENCE_DIR');
            if (is_string($evidenceDir) && $evidenceDir !== '' && is_dir($evidenceDir)) {
                file_put_contents(
                    "{$evidenceDir}/p4-{$this->profile}-concurrency.json",
                    json_encode([
                        'pid1' => $p1Pid,
                        'pid2' => $p2Pid,
                        'observedWaiterPid' => $observedWaiterPid,
                        'observedBlockers' => $observedBlockers,
                        'p1LockHoldMs' => $r1['groupTraces'][0]['lockHoldMs'],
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

    public function testCrashRecoveryAfterDdlBeforeJournalAfterCommitAndDriftMatrix(): void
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
        $app = $this->bootFreshApp([$studioV1Provider]);
        $this->resetDisposable($app, 'app_a');
        $this->resetDisposable($app, 'app_b');

        $appADb = $this->dbName($app, 'app_a');
        $db = $app->make('db')->connection('app_a');
        $compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));

        // --- CRASH 1A: Failure AFTER DDL BEFORE journal mark on PLATFORM set ---
        $platSets = ['flexcms/delivery:tenant'];
        $platPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('crash-plat', $this->profile, $appADb, $platSets)))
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
        // Assert FULL rollback: ZERO partial tables and ZERO journal rows!
        $snapAfterPlatCrash = $compare->captureSnapshot('app_a');
        self::assertSame([], $snapAfterPlatCrash->schemaTables());
        self::assertSame([], $snapAfterPlatCrash->appliedMigrationNames());

        // --- CRASH 1B: Failure AFTER DDL BEFORE journal mark on MODULE set ---
        // First cleanly apply prerequisite Platform packman-modules:tenant
        $prereqPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('prereq', $this->profile, $appADb, ['axiomasoft/packman-modules:tenant'])))
            ->handle(['axiomasoft/packman-modules:tenant'], 'app_a');
        (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($prereqPlan);

        $modSets = ['axiomasoft/packman-modules:tenant', self::STUDIO_SET_ID];
        $modPlan = (new PlanSchema($app->make(SchemaSets::class), $app['config'], $app->make('migrator'), new SchemaPolicy('crash-mod', $this->profile, $appADb, $modSets)))
            ->handle($modSets, 'app_a');
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $crashHooks))->handle($modPlan);
            self::fail('Expected simulated crash after Module DDL.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('simulated_crash_after_ddl:', $e->getMessage());
        }
        // Assert FULL rollback of Module DDL + journal + mod_records (zero orphan owner claims!)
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
        $driftedSnap = $compare->captureSnapshot('app_a');
        $driftDiff = $compare->compareSnapshots($driftedSnap, $cleanExpectedSnap, $modPlan);
        self::assertFalse($driftDiff->matches);
        self::assertNotSame($cleanExpectedSnap->catalogDigest, $driftedSnap->catalogDigest);
        self::assertNotNull($driftDiff->firstDifference);
        self::assertSame('extra', $driftDiff->firstDifference['category']);
        self::assertSame('cst_pickup_points.rogue_col', $driftDiff->firstDifference['name']);
        self::assertSame(self::STUDIO_SET_ID, $driftDiff->firstDifference['setId']);
        // And ApplySchema with expectedCatalog refuses to continue on drift!
        $modPlanWithExpected = (new PlanSchema(
            $app->make(SchemaSets::class),
            $app['config'],
            $app->make('migrator'),
            new SchemaPolicy('drift-block', $this->profile, $appADb, $modSets, expectedCatalog: $cleanExpectedSnap),
        ))->handle($modSets, 'app_a');
        try {
            (new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare))->handle($modPlanWithExpected);
            self::fail('Expected SchemaDriftException(structure_mismatch) on extra column.');
        } catch (SchemaDriftException $e) {
            self::assertSame(SchemaDiff::STATE_STRUCTURE_MISMATCH, $e->errorCode);
        }
        $db->statement('ALTER TABLE cst_pickup_points DROP COLUMN rogue_col');

        // --- N02 DRIFT CASE E: Owner mismatch detected ---
        $db->statement("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 't02_legacy_owner') THEN CREATE ROLE t02_legacy_owner NOLOGIN; END IF; END \$\$");
        $db->statement('ALTER TABLE cst_pickup_points OWNER TO t02_legacy_owner');
        $ownerDriftedSnap = $compare->captureSnapshot('app_a');
        $ownerDiff = $compare->compareSnapshots($ownerDriftedSnap, $cleanExpectedSnap, $modPlan);
        self::assertFalse($ownerDiff->matches);
        self::assertNotSame($cleanExpectedSnap->catalogDigest, $ownerDriftedSnap->catalogDigest);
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

        // --- N02 CASE D: split_connection (DDL executed on app_b while journal runs on app_a) ---
        $this->resetDisposable($app, 'app_a');
        $this->resetDisposable($app, 'app_b');
        $splitApp = $this->bootFreshApp([
            $this->providerOf([
                new SchemaSet('test/split', 'tenant', SchemaScope::Tenant, $this->fixturesDir.'/negative/split-connection', 1),
            ]),
        ]);
        $splitCompare = new CompareSchema($splitApp->make('db'), $splitApp->make(SchemaMigrator::class));
        $splitPlan = (new PlanSchema($splitApp->make(SchemaSets::class), $splitApp['config'], $splitApp->make('migrator'), new SchemaPolicy('split-conn', $this->profile, $appADb, ['test/split:tenant'])))
            ->handle(['test/split:tenant'], 'app_a');
        try {
            (new ApplySchema($splitApp->make('db'), $splitApp->make(SchemaMigrator::class), $splitCompare))->handle($splitPlan);
            self::fail('Expected SchemaSplitConnectionException(split_connection).');
        } catch (SchemaSplitConnectionException $e) {
            self::assertSame('split_connection', $e->errorCode);
        }
        // app_a transaction was rolled back (no journal entry accepted on app_a!)
        self::assertSame([], $splitCompare->captureSnapshot('app_a')->appliedMigrationNames());
    }

    public function testStudioPickupV1ToV2CompatibleUpgradeMatchesCleanV2AndSupportsOldCode(): void
    {
        // 1. Install Studio Pickup v1 on t02_app_v1v2 and insert old v1 records
        $appV1 = $this->bootFreshApp([
            $this->providerOf([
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
            ]),
        ]);
        $appV1['config']->set('database.default', 'app_v1v2');
        $this->resetDisposable($appV1, 'app_v1v2');

        $setsV1V2 = ['axiomasoft/packman-modules:tenant', self::STUDIO_SET_ID];
        $compareV1 = new CompareSchema($appV1->make('db'), $appV1->make(SchemaMigrator::class));
        $planV1 = (new PlanSchema(
            $appV1->make(SchemaSets::class),
            $appV1['config'],
            $appV1->make('migrator'),
            new SchemaPolicy('pickup-v1', $this->profile, 't02_app_v1v2', $setsV1V2, ownerPrefixes: [self::STUDIO_PACKAGE => 'cst'], packageTablePrefixes: [self::STUDIO_PACKAGE => ['cst_']]),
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

        // 2. Upgrade t02_app_v1v2 to Studio Pickup v2 (adds nullable `district` + CHECK)
        $appV2 = $this->bootFreshApp([
            $this->providerOf([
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
            ]),
        ]);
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

        // Old v1 writer updates explicit known columns and inserts a new row without district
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
        $appClean = $this->bootFreshApp([
            $this->providerOf([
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
            ]),
        ]);
        $appClean['config']->set('database.default', 'app_v2clean');
        $this->resetDisposable($appClean, 'app_v2clean');
        $compareClean = new CompareSchema($appClean->make('db'), $appClean->make(SchemaMigrator::class));
        $planCleanV2 = (new PlanSchema(
            $appClean->make(SchemaSets::class),
            $appClean['config'],
            $appClean->make('migrator'),
            new SchemaPolicy('pickup-v2-clean', $this->profile, 't02_app_v2clean', $setsV1V2, ownerPrefixes: [self::STUDIO_PACKAGE => 'cst'], packageTablePrefixes: [self::STUDIO_PACKAGE => ['cst_']]),
        ))->handle($setsV1V2, 'app_v2clean');
        $cleanReport = (new ApplySchema($appClean->make('db'), $appClean->make(SchemaMigrator::class), $compareClean))->handle($planCleanV2);
        self::assertTrue($cleanReport->diff->matches);

        // Compare catalog structure of v1->v2 upgraded DB vs clean v2 DB!
        $v1v2VsClean = $compareClean->compareSnapshots($upgradeReport->diff->snapshot, $cleanReport->diff->snapshot, $planCleanV2);
        self::assertTrue(
            $v1v2VsClean->matches,
            'v1->v2 upgrade catalog must match clean v2 install: '.json_encode($v1v2VsClean->toArray()),
        );
        self::assertSame($cleanReport->diff->actualDigest, $upgradeReport->diff->actualDigest);
    }

    public function testSingleHostCliCommandPlanCompareApply(): void
    {
        $app = $this->bootFreshApp();
        $this->resetDisposable($app, 'app_a');
        $appADb = $this->dbName($app, 'app_a');
        $mapPath = $this->repoRoot.'/profiles/schema-map.json';
        $subset = 'axiomasoft/packman-modules:tenant,flexcms/delivery:tenant,axiomasoft/corex-media:tenant';

        /** @var Kernel $kernel */
        $kernel = $app->make(Kernel::class);

        // 1. --mode=plan
        $rcPlan = $kernel->call('flexcms:schema', [
            '--mode' => 'plan',
            '--profile' => $this->profile,
            '--connection' => 'app_a',
            '--database' => $appADb,
            '--map' => $mapPath,
            '--sets' => $subset,
            '--json' => true,
        ]);
        $planOut = $kernel->output();
        self::assertSame(0, $rcPlan, $planOut);
        $planJson = json_decode($planOut, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->profile, $planJson['profile']);

        // 2. --mode=compare (before apply -> fails with exit 1, state=before_clean)
        $rcCompareBefore = $kernel->call('flexcms:schema', [
            '--mode' => 'compare',
            '--profile' => $this->profile,
            '--connection' => 'app_a',
            '--database' => $appADb,
            '--map' => $mapPath,
            '--sets' => $subset,
            '--json' => true,
        ]);
        $cmpBeforeOut = $kernel->output();
        self::assertSame(1, $rcCompareBefore, $cmpBeforeOut);
        $cmpBefore = json_decode($cmpBeforeOut, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SchemaDiff::STATE_BEFORE_CLEAN, $cmpBefore['state']);

        // 3. --mode=apply
        $rcApply = $kernel->call('flexcms:schema', [
            '--mode' => 'apply',
            '--profile' => $this->profile,
            '--connection' => 'app_a',
            '--database' => $appADb,
            '--map' => $mapPath,
            '--sets' => $subset,
            '--json' => true,
        ]);
        $applyOut = $kernel->output();
        self::assertSame(0, $rcApply, $applyOut);
        $applyJson = json_decode($applyOut, true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($applyJson['applied']);

        // 4. --mode=compare (after apply -> exit 0, matches=true, state=applied_clean)
        $rcCompareAfter = $kernel->call('flexcms:schema', [
            '--mode' => 'compare',
            '--profile' => $this->profile,
            '--connection' => 'app_a',
            '--database' => $appADb,
            '--map' => $mapPath,
            '--sets' => $subset,
            '--json' => true,
        ]);
        $cmpAfterOut = $kernel->output();
        self::assertSame(0, $rcCompareAfter, $cmpAfterOut);
        $cmpAfter = json_decode($cmpAfterOut, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($cmpAfter['matches']);
        self::assertSame(SchemaDiff::STATE_APPLIED_CLEAN, $cmpAfter['state']);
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
