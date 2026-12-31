<?php

declare(strict_types=1);

namespace Tests\Acceptance\Journey;

use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Execution\ApplySchema;
use Flex\Schema\Execution\CompareSchema;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Enums\SchemaScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestEnvironment;

/**
 * 4-way PostgreSQL 17 catalog equivalence verification via Flex\Schema\Execution\CompareSchema:
 *   1. Clean apply (N) on pg-app
 *   2. Independent replay + idempotent repeat (N) on pg-app
 *   3. 2-CLI concurrent race under advisory lock (N) on pg-app
 *   4. Control-plane Dedicated scope clean vs replay on independent pg-control cluster
 */
final class FullCatalogEquivalenceTest extends TestCase
{
    private const string APP_SCHEMA = 'p12_cat_app_equiv';

    private const string CONTROL_SCHEMA = 'p12_cat_ctrl_equiv';

    /** @var list<string> */
    private const array APP_MIGRATIONS = [
        'core/foundation/database/migrations/tenant/2026_10_01_010040_create_sys_settings.php',
        'core/foundation/database/migrations/tenant/2026_12_30_010045_harden_sys_settings.php',
        'core/foundation/database/migrations/tenant/2026_12_31_010050_add_sys_settings_lookup_indexes.php',
        'core/runtime/database/migrations/2026_12_30_000100_create_rt_apps_tables.php',
        'extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000101_create_v_blobs_table.php',
        'extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000102_create_v_blob_references_table.php',
        'extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000103_add_wrapped_dek_to_v_blobs_table.php',
        'core/dam/database/migrations/tenant/2026_10_01_100010_create_med_files.php',
        'core/dam/database/migrations/tenant/2026_10_01_100020_create_med_relations.php',
        'core/dam/database/migrations/tenant/2026_10_01_100030_create_med_operations.php',
        'core/dam/database/migrations/tenant/2026_10_01_100040_create_med_conversions.php',
        'core/dam/database/migrations/tenant/2026_10_01_100995_add_lookup_indexes.php',
        'core/dam/database/migrations/tenant/2026_12_30_100100_create_med_dam_tables.php',
        'core/identity/database/migrations/2026_12_30_000100_create_identity_tables.php',
        'core/identity/database/migrations/2026_12_30_000110_create_sessions.php',
        'core/trust/database/migrations/2026_12_15_000010_create_trs_tables.php',
        'core/setup/database/migrations/2026_12_15_000020_create_stp_tables.php',
        'core/system/database/migrations/tenant/2026_12_15_000030_create_sys_tables.php',
        'packages/site/database/migrations/2026_12_16_000030_create_site_tables.php',
        'packages/site/database/migrations/2026_12_30_000200_add_app_id_to_site_sites.php',
        'packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php',
        'packages/media/database/migrations/2026_12_30_000100_create_cms_med_tables.php',
        'packages/publication/database/migrations/tenant/2026_12_30_000200_create_pub_release_tables.php',
        'core/extensions/database/migrations/2026_12_30_000300_create_ext_tables.php',
        'packages/forms/database/migrations/2026_12_30_000400_create_frm_tables.php',
        'packages/bundle/database/migrations/2026_12_31_000200_create_bnd_tables.php',
        'packages/chat/database/migrations/2026_12_26_000100_create_cht_site_spaces.php',
    ];

    /** @var list<string> */
    private const array CONTROL_MIGRATIONS = [
        'core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
    ];

    private ?DatabaseManager $dbManager = null;

    private string $appDbName = '';

    private bool $createdPgTrgm = false;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $appCfg = TestEnvironment::pgConnectionConfig('app');
        $ctrlCfg = TestEnvironment::pgConnectionConfig('control');
        $this->appDbName = (string) ($appCfg['database'] ?? 'postgres');

        $app->singleton('config', static fn (): Repository => new Repository([
            'database' => [
                'default' => 'app',
                'connections' => ['app' => $appCfg, 'control' => $ctrlCfg],
            ],
            'vaulter' => ['database' => ['connection' => 'app', 'prefix' => 'v_']],
        ]));
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->singleton('filesystem', static fn (Application $a): FilesystemManager => new FilesystemManager($a));
        $app->singleton(Factory::class, static fn (Application $a): FilesystemManager => $a->make('filesystem'));

        $capsule = new Capsule($app);
        $capsule->addConnection($appCfg, 'app');
        $capsule->addConnection($ctrlCfg, 'control');
        $capsule->getDatabaseManager()->setDefaultConnection('app');
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $dbManager = $capsule->getDatabaseManager();
        $app->instance('db', $dbManager);
        $app->instance('db.schema', $capsule->getConnection('app')->getSchemaBuilder());
        $app->instance('db.connection', $capsule->getConnection('app'));
        $this->dbManager = $dbManager;
    }

    protected function tearDown(): void
    {
        if ($this->dbManager instanceof DatabaseManager) {
            foreach ([['app', self::APP_SCHEMA], ['control', self::CONTROL_SCHEMA]] as [$connName, $schema]) {
                try {
                    $conn = $this->dbManager->connection($connName);
                    $conn->statement('RESET search_path');
                    $conn->statement("DROP SCHEMA IF EXISTS {$schema} CASCADE");
                    if ($connName === 'app' && $this->createdPgTrgm) {
                        $conn->statement('DROP EXTENSION IF EXISTS pg_trgm');
                    }
                    $conn->disconnect();
                } catch (\Throwable) {
                    // Best-effort cleanup.
                }
            }
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_four_way_pg17_catalog_equivalence_clean_replay_race_and_control(): void
    {
        $dbManager = $this->dbManager ?? throw new \LogicException('DB manager not initialized.');
        $appConn = $dbManager->connection('app');
        $ctrlConn = $dbManager->connection('control');

        $appSysId = $this->systemIdentifier($appConn);
        $ctrlSysId = $this->systemIdentifier($ctrlConn);
        self::assertNotSame($appSysId, $ctrlSysId, 'pg-app and pg-control must be independent PostgreSQL 17 clusters.');

        $compare = new CompareSchema($dbManager, $this->noopMigrator());

        // Ensure shared PG extension lives in `public` consistently across clean, replay, and 2-CLI race runs,
        // and clean it up in tearDown() if this test created it (so other tests that isolate `search_path` remain unaffected).
        $extCheck = $appConn->selectOne("SELECT 1 AS exists_flag FROM pg_extension WHERE extname = 'pg_trgm'");
        if ($extCheck === null) {
            $appConn->statement('CREATE EXTENSION pg_trgm WITH SCHEMA public');
            $this->createdPgTrgm = true;
        }

        // 1. Clean apply (N)
        $this->resetSchema($appConn, self::APP_SCHEMA);
        $appliedClean = $this->applyMigrations($appConn, self::APP_SCHEMA, self::APP_MIGRATIONS);
        self::assertCount(count(self::APP_MIGRATIONS), $appliedClean);
        $cleanSnap = $this->captureNormalized($compare, $appConn, 'app', self::APP_SCHEMA);
        self::assertSame([], $cleanSnap->journalDuplicates);

        // 2. Independent replay + idempotent repeat (N)
        $this->resetSchema($appConn, self::APP_SCHEMA);
        $appliedReplay = $this->applyMigrations($appConn, self::APP_SCHEMA, self::APP_MIGRATIONS);
        $appliedRepeat = $this->applyMigrations($appConn, self::APP_SCHEMA, self::APP_MIGRATIONS);
        self::assertCount(count(self::APP_MIGRATIONS), $appliedReplay);
        self::assertSame([], $appliedRepeat, 'Idempotent repeat must apply 0 migrations.');
        $replaySnap = $this->captureNormalized($compare, $appConn, 'app', self::APP_SCHEMA);

        // 3. 2-CLI concurrent race under advisory lock (N)
        $this->resetSchema($appConn, self::APP_SCHEMA);
        $raceWorkers = $this->runTwoRaceWorkers(self::APP_SCHEMA, self::APP_MIGRATIONS);
        self::assertNotSame($raceWorkers[0]['pgPid'], $raceWorkers[1]['pgPid'], 'Race workers must use distinct PG PIDs.');
        $totalApplied = $raceWorkers[0]['appliedCount'] + $raceWorkers[1]['appliedCount'];
        self::assertSame(count(self::APP_MIGRATIONS), $totalApplied, 'Exactly one race winner must apply all N migrations.');
        self::assertContains(0, [$raceWorkers[0]['appliedCount'], $raceWorkers[1]['appliedCount']]);
        $raceSnap = $this->captureNormalized($compare, $appConn, 'app', self::APP_SCHEMA);

        // Compare clean vs replay vs 2-CLI race using CompareSchema::compareSnapshots()
        $plan = $this->dummyPlan('app', self::APP_SCHEMA, $cleanSnap, self::APP_MIGRATIONS);
        $diffCleanReplay = $compare->compareSnapshots($replaySnap, $cleanSnap, $plan);
        $diffCleanRace = $compare->compareSnapshots($raceSnap, $cleanSnap, $plan);

        self::assertTrue($diffCleanReplay->matches, 'Replay drift: '.json_encode($diffCleanReplay->firstDifference));
        self::assertTrue($diffCleanRace->matches, '2-CLI race drift: '.json_encode($diffCleanRace->firstDifference));
        self::assertSame($cleanSnap->catalogDigest, $replaySnap->catalogDigest);
        self::assertSame($cleanSnap->catalogDigest, $raceSnap->catalogDigest);

        // 4. Control-plane Dedicated scope clean vs replay on independent pg-control cluster
        $this->resetSchema($ctrlConn, self::CONTROL_SCHEMA);
        $ctrlCleanApplied = $this->applyMigrations($ctrlConn, self::CONTROL_SCHEMA, self::CONTROL_MIGRATIONS);
        self::assertCount(count(self::CONTROL_MIGRATIONS), $ctrlCleanApplied);
        $ctrlCleanSnap = $this->captureNormalized($compare, $ctrlConn, 'control', self::CONTROL_SCHEMA);

        $this->resetSchema($ctrlConn, self::CONTROL_SCHEMA);
        $this->applyMigrations($ctrlConn, self::CONTROL_SCHEMA, self::CONTROL_MIGRATIONS);
        $ctrlRepeatApplied = $this->applyMigrations($ctrlConn, self::CONTROL_SCHEMA, self::CONTROL_MIGRATIONS);
        self::assertSame([], $ctrlRepeatApplied);
        $ctrlReplaySnap = $this->captureNormalized($compare, $ctrlConn, 'control', self::CONTROL_SCHEMA);

        $ctrlPlan = $this->dummyPlan('control', self::CONTROL_SCHEMA, $ctrlCleanSnap, self::CONTROL_MIGRATIONS);
        $ctrlDiff = $compare->compareSnapshots($ctrlReplaySnap, $ctrlCleanSnap, $ctrlPlan);
        self::assertTrue($ctrlDiff->matches, 'Control-plane drift: '.json_encode($ctrlDiff->firstDifference));
        self::assertSame($ctrlCleanSnap->catalogDigest, $ctrlReplaySnap->catalogDigest);

        // Negative control: mutated snapshot MUST be detected as mismatch by CompareSchema.
        $mutated = $cleanSnap->normalizedStructure();
        /** @var array<string, mixed> $relations */
        $relations = is_array($mutated['relations'] ?? null) ? $mutated['relations'] : [];
        $relations['drift_injected_table'] = [
            'nspname' => self::APP_SCHEMA,
            'relkind' => 'r',
            'role_name' => 'postgres',
            'relpersistence' => 'p',
            'relrowsecurity' => false,
            'relforcerowsecurity' => false,
            'relacl' => '{}',
        ];
        ksort($relations, SORT_STRING);
        $mutated['relations'] = $relations;
        $mutatedSnap = SchemaCatalogSnapshot::fromNormalizedArray($mutated, 'app', $this->appDbName, self::APP_SCHEMA);
        $negDiff = $compare->compareSnapshots($mutatedSnap, $cleanSnap, $plan);
        self::assertFalse($negDiff->matches);
        self::assertNotNull($negDiff->firstDifference);
    }

    private function captureNormalized(CompareSchema $compare, Connection $conn, string $connectionName, string $schema): SchemaCatalogSnapshot
    {
        $conn->statement('RESET search_path');

        return $compare->captureSnapshot($connectionName, $schema);
    }

    private function resetSchema(Connection $conn, string $schema): void
    {
        $conn->statement('RESET search_path');
        $conn->statement("DROP SCHEMA IF EXISTS {$schema} CASCADE");
        $conn->statement("CREATE SCHEMA {$schema}");
    }

    /**
     * @param  list<string>  $migrations
     * @return list<string>
     */
    private function applyMigrations(Connection $conn, string $schema, array $migrations): array
    {
        $root = dirname(__DIR__, 3);
        $dbName = $conn->getDatabaseName();
        $lockKey = ApplySchema::advisoryLockKey($dbName, $schema);
        $applied = [];

        $conn->select('SELECT pg_advisory_lock(?)', [$lockKey]);
        try {
            $conn->statement("SET search_path TO {$schema}, public, pg_temp");
            $conn->statement(<<<'SQL'
                CREATE TABLE IF NOT EXISTS migrations (
                    id serial PRIMARY KEY,
                    migration varchar(255) NOT NULL UNIQUE,
                    batch integer NOT NULL
                )
                SQL);

            /** @var list<string> $existing */
            $existing = array_map(
                static fn (mixed $v): string => is_string($v) ? $v : '',
                $conn->table('migrations')->pluck('migration')->all(),
            );
            $existingSet = array_fill_keys($existing, true);

            foreach ($migrations as $relPath) {
                $name = basename($relPath, '.php');
                if (isset($existingSet[$name])) {
                    continue;
                }
                $conn->beginTransaction();
                try {
                    $mig = require $root.'/'.$relPath;
                    self::assertIsObject($mig);
                    self::assertTrue(method_exists($mig, 'up'));
                    $mig->up();
                    $conn->table('migrations')->insert(['migration' => $name, 'batch' => 1]);
                    $conn->commit();
                    $applied[] = $name;
                } catch (\Throwable $e) {
                    if ($conn->transactionLevel() > 0) {
                        $conn->rollBack();
                    }
                    throw $e;
                }
            }
        } finally {
            $conn->select('SELECT pg_advisory_unlock(?)', [$lockKey]);
        }

        return $applied;
    }

    /**
     * @param  list<string>  $migrations
     * @return list<array{workerId: string, pgPid: int, appliedCount: int, applied: list<string>}>
     */
    private function runTwoRaceWorkers(string $schema, array $migrations): array
    {
        $barrierDir = sys_get_temp_dir().'/flexcms-p12-race-'.bin2hex(random_bytes(4));
        mkdir($barrierDir, 0700, true);
        $workerScript = __DIR__.'/catalog_race_worker.php';
        $processes = [];

        try {
            foreach (['A', 'B'] as $workerId) {
                $specFile = $barrierDir.'/spec.'.$workerId.'.json';
                file_put_contents($specFile, json_encode([
                    'workerId' => $workerId,
                    'barrierDir' => $barrierDir,
                    'schema' => $schema,
                    'migrations' => $migrations,
                ], JSON_THROW_ON_ERROR));
                $proc = new Process([PHP_BINARY, $workerScript, $specFile], dirname(__DIR__, 3), ['APP_ENV' => 'testing']);
                $proc->setTimeout(30);
                $proc->start();
                $processes[] = $proc;
            }

            $deadline = hrtime(true) + 15_000_000_000;
            while (! is_file($barrierDir.'/ready.A') || ! is_file($barrierDir.'/ready.B')) {
                foreach ($processes as $proc) {
                    if (! $proc->isRunning()) {
                        self::fail('Catalog race worker exited before barrier: '.$proc->getErrorOutput().' / '.$proc->getOutput());
                    }
                }
                if (hrtime(true) > $deadline) {
                    self::fail('Timed out waiting for catalog race workers.');
                }
                usleep(500);
            }

            file_put_contents($barrierDir.'/go', 'go');

            $results = [];
            foreach ($processes as $proc) {
                $proc->wait();
                self::assertSame(0, $proc->getExitCode(), 'Race worker failed: '.$proc->getErrorOutput().' / '.$proc->getOutput());
                /** @var array{workerId: string, pgPid: int, appliedCount: int, applied: list<string>} $decoded */
                $decoded = json_decode(trim($proc->getOutput()), true, flags: JSON_THROW_ON_ERROR);
                $results[] = $decoded;
            }

            return $results;
        } finally {
            $files = glob($barrierDir.'/*');
            foreach ($files !== false ? $files : [] as $file) {
                @unlink($file);
            }
            @rmdir($barrierDir);
        }
    }

    /** @param list<string> $migrations */
    private function dummyPlan(string $connection, string $schema, SchemaCatalogSnapshot $expected, array $migrations): SchemaPlan
    {
        $entries = [];
        foreach ($migrations as $relPath) {
            $entries[] = [
                'connection' => $connection,
                'scope' => $connection === 'control' ? SchemaScope::Dedicated->value : SchemaScope::Tenant->value,
                'lifecycle' => 'platform',
                'setId' => 'p12/equiv:'.$connection,
                'setVersion' => 1,
                'owner' => 'p12/equiv',
                'requiresSets' => [],
                'migration' => basename($relPath, '.php'),
                'path' => $relPath,
                'sha256' => (string) hash_file('sha256', dirname(__DIR__, 3).'/'.$relPath),
                'tables' => [],
                'alteredTables' => [],
                'indexes' => [],
                'hasTablesFalse' => false,
            ];
        }

        return new SchemaPlan(
            releaseId: 'p12-equiv',
            profile: 'cms',
            connection: $connection,
            database: $expected->database,
            schemaName: $schema,
            groups: [],
            migrations: $entries,
            prefixOwners: [],
            tableOwners: [],
            compatibilityIssues: [],
            planDigest: str_repeat('0', 64),
            expectedCatalog: $expected,
        );
    }

    private function systemIdentifier(Connection $conn): string
    {
        $row = $conn->selectOne('SELECT system_identifier::text AS id FROM pg_control_system()');
        self::assertIsObject($row);
        self::assertTrue(property_exists($row, 'id') && is_string($row->id));

        return $row->id;
    }

    private function noopMigrator(): SchemaMigrator
    {
        return new class implements SchemaMigrator
        {
            public function migrate(SchemaScope $scope, ?string $connection = null, bool $includeModules = false): array
            {
                return [];
            }

            public function migrateSets(array $ids, ?string $connection = null): array
            {
                return [];
            }

            public function status(SchemaScope $scope, ?string $connection = null): array
            {
                return [];
            }
        };
    }
}
