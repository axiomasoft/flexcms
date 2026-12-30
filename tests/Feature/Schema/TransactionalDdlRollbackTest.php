<?php

declare(strict_types=1);

namespace Tests\Feature\Schema;

use FlexCMS\Foundation\Modules\Exceptions\LifecycleLockException;
use FlexCMS\Foundation\Modules\Lifecycle\InMemoryModuleStateStore;
use FlexCMS\Foundation\Modules\Lifecycle\LifecycleLockStrategy;
use FlexCMS\Foundation\Modules\Lifecycle\TransactionalModuleManager;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestEnvironment;

final class TransactionalDdlRollbackTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'p02_tx_ddl_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $conn = $capsule->getConnection('pgsql');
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

        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('SET search_path TO public');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        parent::tearDown();
    }

    public function test_failing_non_core_module_ddl_rolls_back_completely_and_marks_degraded_until_repair(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        $locks = new LifecycleLockStrategy;
        $state = new InMemoryModuleStateStore(['flexcms/demo' => 'available'], initialEpoch: 1);
        $manager = new TransactionalModuleManager($locks, $state);

        try {
            $manager->enableWithMigration(
                module: 'flexcms/demo',
                migrationRunner: static function (Connection $c): never {
                    $c->statement('CREATE TABLE demo_partial_table (id bigint PRIMARY KEY)');
                    throw new RuntimeException('Simulated migration failure mid-DDL');
                },
                isCore: false,
                connection: $conn,
            );
            self::fail('Expected simulated migration failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated migration failure mid-DDL', $e->getMessage());
        }

        $exists = $conn->selectOne(
            'SELECT to_regclass(?) AS tbl',
            [$this->schemaName.'.demo_partial_table'],
        );
        self::assertNull($exists->tbl ?? null, 'PostgreSQL must roll back all DDL on failure.');
        self::assertSame('degraded', $state->statusOf('flexcms/demo'));
        self::assertSame(2, $state->currentEpoch());

        $manager->repair(
            module: 'flexcms/demo',
            recoveryRunner: static function (Connection $c): void {
                $c->statement('CREATE TABLE demo_partial_table (id bigint PRIMARY KEY)');
            },
            connection: $conn,
        );

        $repaired = $conn->selectOne(
            'SELECT to_regclass(?) AS tbl',
            [$this->schemaName.'.demo_partial_table'],
        );
        self::assertNotNull($repaired->tbl ?? null);
        self::assertSame('enabled', $state->statusOf('flexcms/demo'));
        self::assertSame(3, $state->currentEpoch());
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
