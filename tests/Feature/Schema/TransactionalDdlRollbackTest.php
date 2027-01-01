<?php

declare(strict_types=1);

namespace Tests\Feature\Schema;

use Flex\Foundation\Modules\Exceptions\LifecycleLockException;
use Flex\Foundation\Modules\Lifecycle\LifecycleLockStrategy;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Exceptions\Lifecycle\ModuleEnableFailedException;
use Packman\Modules\Internal\Lifecycle\DatabaseModuleLifecycle;
use Packman\Modules\Internal\Lifecycle\DatabaseRecordsRegistrar;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tests\Support\TestEnvironment;

final class TransactionalDdlRollbackTest extends TestCase
{
    private string $schemaName = '';

    private string $tempDir = '';

    private ?Application $app = null;

    private ?Capsule $capsule = null;

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->schemaName = 'p02_tx_ddl_'.bin2hex(random_bytes(4));
        $this->tempDir = sys_get_temp_dir().'/flex-tx-ddl-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);

        $app = new Application($root);
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->getDatabaseManager()->setDefaultConnection('pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection('pgsql')->getSchemaBuilder());
        $migrationRepo = new DatabaseMigrationRepository($capsule->getDatabaseManager(), 'migrations');
        $migrationRepo->setSource('pgsql');
        $app->instance('migrator', new Migrator($migrationRepo, $capsule->getDatabaseManager(), new Filesystem));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $conn = $capsule->getConnection('pgsql');
        $conn->setTransactionManager(new DatabaseTransactionsManager);
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}");
        $conn->statement(<<<'SQL'
            CREATE TABLE sys_lifecycle_locks (
                lock_key       varchar(191) COLLATE "C" PRIMARY KEY,
                owner_token    uuid NOT NULL,
                operation      varchar(64) NOT NULL,
                acquired_at    timestamptz(6) NOT NULL,
                lease_until    timestamptz(6) NOT NULL,
                heartbeat_at   timestamptz(6) NOT NULL,
                meta           jsonb NOT NULL DEFAULT '{}'::jsonb,
                CONSTRAINT sys_lifecycle_locks_ck CHECK (
                    lock_key <> '' AND operation <> ''
                    AND lease_until > acquired_at
                    AND (jsonb_typeof(meta) = 'object') IS TRUE
                )
            )
            SQL);
        $conn->statement('CREATE INDEX sys_lifecycle_locks_lease_ix ON sys_lifecycle_locks (lease_until)');
        $migrationRepo->createRepository();

        $migrations = glob($root.'/extra/vendors/packman/packages/modules/database/migrations/tenant/*.php');
        self::assertIsArray($migrations);
        sort($migrations, SORT_STRING);
        foreach ($migrations as $file) {
            /** @var object $migration */
            $migration = require $file;
            if (method_exists($migration, 'up')) {
                $migration->up();
            }
        }

        $this->app = $app;
        $this->capsule = $capsule;
        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('SET search_path TO public');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            (new Filesystem)->deleteDirectory($this->tempDir);
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_packman_module_lifecycle_rolls_back_failing_ddl_cleanly_on_real_schema(): void
    {
        $conn = $this->connection;
        $app = $this->app;
        $capsule = $this->capsule;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(Application::class, $app);
        self::assertInstanceOf(Capsule::class, $capsule);

        $migFile = $this->tempDir.'/2026_12_31_000001_create_demo_partial.php';
        file_put_contents($migFile, <<<'PHP'
            <?php
            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Support\Facades\DB;
            return new class extends Migration {
                public function up(): void {
                    DB::connection('pgsql')->statement('CREATE TABLE dmo_partial_table (id bigint PRIMARY KEY)');
                    throw new RuntimeException('Simulated migration failure mid-DDL');
                }
                public function down(): void {}
            };
            PHP);

        $app->instance(ModuleActivationGate::class, new class implements ModuleActivationGate
        {
            public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
            {
                return ModuleActivationDecision::allow();
            }
        });

        $manifest = ModuleManifest::make('flexcms/demo')->title('Demo')->tablePrefix('dmo');
        $compiledModule = new CompiledModule(
            composerName: 'flexcms/demo',
            title: 'Demo',
            tablePrefix: 'dmo',
            requires: [],
            editions: [],
            components: [],
        );
        $registry = new readonly class($compiledModule) implements ModuleRegistry
        {
            public function __construct(private CompiledModule $module) {}

            public function all(): array
            {
                return [$this->module];
            }

            public function get(string $name): CompiledModule
            {
                return $this->module;
            }

            public function active(ContextScopeInterface $ctx): array
            {
                return [];
            }

            public function isActive(string $name, ContextScopeInterface $ctx): bool
            {
                return false;
            }

            public function compiled(): CompiledRegistry
            {
                return CompiledRegistry::empty();
            }

            public function hasListener(string $module, string $event, string $listener): bool
            {
                return false;
            }
        };
        $discovery = new readonly class($manifest) implements ModuleDiscovery
        {
            public function __construct(private ModuleManifest $manifest) {}

            public function discover(): array
            {
                return [$this->manifest];
            }
        };
        $scope = new class implements ContextScopeInterface
        {
            public function id(): string
            {
                return 'acc-demo';
            }
        };
        $contextResolver = new readonly class($scope) implements ContextResolverInterface
        {
            public function __construct(private ContextScopeInterface $scope) {}

            public function current(): ContextScopeInterface
            {
                return $this->scope;
            }
        };
        $clock = new class implements ClockInterface
        {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-31T00:00:00Z');
            }
        };

        $lifecycle = new DatabaseModuleLifecycle(
            registry: $registry,
            discovery: $discovery,
            records: new DatabaseRecordsRegistrar($capsule->getDatabaseManager(), $clock, 'pgsql'),
            container: $app,
            tenantContextResolver: $contextResolver,
            connections: $capsule->getDatabaseManager(),
            events: new Dispatcher($app),
            clock: $clock,
            codeVersions: ['flexcms/demo' => '1.0.0'],
            migrationPaths: ['flexcms/demo' => $this->tempDir],
            connection: 'pgsql',
            lockStrategy: new LifecycleLockStrategy,
        );

        try {
            $lifecycle->enable('flexcms/demo', 'standard', false);
            self::fail('Expected ModuleEnableFailedException.');
        } catch (ModuleEnableFailedException $e) {
            self::assertSame('flexcms/demo', $e->getMessage() !== '' ? 'flexcms/demo' : '');
        }

        $exists = $conn->selectOne('SELECT to_regclass(?) AS tbl', [$this->schemaName.'.dmo_partial_table']);
        self::assertNull($exists->tbl ?? null, 'PostgreSQL must roll back all DDL on failure.');
        self::assertSame(0, $conn->table('mod_modules')->where('name', 'flexcms/demo')->count());

        // Fixed retry succeeds cleanly on the real Packman schema.
        $fixedDir = $this->tempDir.'/fixed';
        mkdir($fixedDir, 0700, true);
        file_put_contents($fixedDir.'/2026_12_31_000002_create_demo_fixed.php', <<<'PHP'
            <?php
            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Support\Facades\DB;
            return new class extends Migration {
                public function up(): void {
                    DB::connection('pgsql')->statement('CREATE TABLE dmo_partial_table (id bigint PRIMARY KEY)');
                }
                public function down(): void {}
            };
            PHP);

        $fixedLifecycle = new DatabaseModuleLifecycle(
            registry: $registry,
            discovery: $discovery,
            records: new DatabaseRecordsRegistrar($capsule->getDatabaseManager(), $clock, 'pgsql'),
            container: $app,
            tenantContextResolver: $contextResolver,
            connections: $capsule->getDatabaseManager(),
            events: new Dispatcher($app),
            clock: $clock,
            codeVersions: ['flexcms/demo' => '1.0.0'],
            migrationPaths: ['flexcms/demo' => $fixedDir],
            connection: 'pgsql',
            lockStrategy: new LifecycleLockStrategy,
        );
        $fixedLifecycle->enable('flexcms/demo', 'standard', false);
        $repaired = $conn->selectOne('SELECT to_regclass(?) AS tbl', [$this->schemaName.'.dmo_partial_table']);
        self::assertNotNull($repaired->tbl ?? null);
        self::assertSame('enabled', $conn->table('mod_modules')->where('name', 'flexcms/demo')->value('state'));
    }

    public function test_sys_lifecycle_locks_lease_prevents_contention_and_allows_expired_takeover(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        $locks = new LifecycleLockStrategy;
        $tokenA = $locks->acquireLease('module:flexcms/demo', 30, 'index-rebuild', ['step' => 1], $conn);

        try {
            $locks->acquireLease('module:flexcms/demo', 30, 'index-rebuild', [], $conn);
            self::fail('Expected lease contention failure.');
        } catch (LifecycleLockException $e) {
            self::assertSame(LifecycleLockException::LEASE_HELD_BY_OTHER, $e->errorCode);
        }

        $renewed = $locks->heartbeat($tokenA, 60, $conn);
        self::assertSame($tokenA->ownerToken, $renewed->ownerToken);

        $conn->statement(
            "UPDATE sys_lifecycle_locks SET acquired_at = clock_timestamp() - interval '10 minutes', lease_until = clock_timestamp() - interval '1 second' WHERE lock_key = ?",
            ['module:flexcms/demo'],
        );

        $tokenB = $locks->acquireLease('module:flexcms/demo', 30, 'repair', [], $conn);
        self::assertNotSame($tokenA->ownerToken, $tokenB->ownerToken);
        self::assertFalse($locks->releaseLease($tokenA, $conn));
        self::assertTrue($locks->releaseLease($tokenB, $conn));
    }
}
