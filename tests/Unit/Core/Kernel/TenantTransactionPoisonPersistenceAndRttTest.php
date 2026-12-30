<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use Closure;
use FlexCMS\Kernel\Database\IsolationLevel;
use FlexCMS\Kernel\Database\TenantConnectionLostException;
use FlexCMS\Kernel\Database\TenantContextSwitchException;
use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Kernel\Scope\TenantBindingExpectation;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Unit\Core\Kernel\Support\FakePdo;
use Tests\Unit\Core\Kernel\Support\FakePgConnection;

final class TenantTransactionPoisonPersistenceAndRttTest extends TestCase
{
    private function makeContext(): ScopeContext
    {
        $incarnation = '0194f3a0-0003-7000-8000-000000000004';
        $scopeId = '0194f3a0-0005-7000-8000-000000000006';

        return new ScopeContext(
            gucPrefix: 'tenant_ns',
            accountId: '0194f3a0-0002-7000-8000-000000000003',
            incarnation: $incarnation,
            scopeId: $scopeId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$scopeId],
            actorId: '0194f3a0-0004-7000-8000-000000000005',
            activeRoleId: '0194f3a0-0006-7000-8000-000000000007',
            searchPath: SchemaSearchPath::from(['org', 'access', 'ext']),
            activeRoleSlug: 'sales_manager',
            binding: new TenantBindingExpectation(
                resourceRef: 'pg:0194f3a0-0001-7000-8000-000000000001',
                incarnation: $incarnation,
                recoveryGeneration: 'abcdef0123456789abcdef0123456789',
            ),
            statementTimeoutMs: 350,
        );
    }

    private function makeConnection(ScopeContext $ctx, ?FakePdo $pdo = null): FakePgConnection
    {
        $db = new FakePgConnection($pdo);
        $db->tenantBinding = [
            'singleton' => true,
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $ctx->binding instanceof TenantBindingExpectation ? $ctx->binding->resourceRef : 'pg:default',
            'incarnation' => $ctx->incarnation,
            'recovery_generation' => $ctx->binding instanceof TenantBindingExpectation ? ($ctx->binding->recoveryGeneration ?? 'abcdef0123456789abcdef0123456789') : 'abcdef0123456789abcdef0123456789',
        ];

        return $db;
    }

    public function test_poison_persists_across_transactions_until_explicit_clear_poison(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = $this->makeConnection($ctx, $pdo);

        // Trigger mid-transaction transport loss (lost inTransaction state on PDO)
        try {
            TenantSqlTransaction::run($db, $ctx, static function () use ($pdo): void {
                $pdo->simulatedInTransaction = false;
            });
            self::fail('Expected TenantConnectionLostException when PDO leaves transaction.');
        } catch (TenantConnectionLostException) {
            self::assertTrue(TenantSqlTransaction::isPoisoned($pdo));
        }

        // Subsequent run on the SAME PDO must fail immediately BEFORE issuing BEGIN
        $statementCountBefore = count($db->executedStatements);
        $caughtPoisoned = null;
        try {
            TenantSqlTransaction::run($db, $ctx, fn (): never => self::fail('Poisoned PDO must never execute callback.'));
        } catch (TenantConnectionLostException $e) {
            $caughtPoisoned = $e;
            self::assertSame($statementCountBefore, count($db->executedStatements));
        }
        self::assertInstanceOf(TenantConnectionLostException::class, $caughtPoisoned, 'Expected TenantConnectionLostException on poisoned PDO reuse.');

        // Only explicit clearPoison (called after ConnectionHygiene::resetAll DISCARD ALL) clears poison
        TenantSqlTransaction::clearPoison($pdo);
        self::assertFalse(TenantSqlTransaction::isPoisoned($pdo));

        $result = TenantSqlTransaction::run($db, $ctx, static fn (): string => 'recovered');
        self::assertSame('recovered', $result);
    }

    public function test_happy_path_issues_zero_extra_backend_pid_rtt_and_enforces_fm09_order(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        $result = TenantSqlTransaction::run(
            $db,
            $ctx,
            static function (ConnectionInterface $conn, ScopeContext $resolvedCtx): string {
                return TenantSqlTransaction::run(
                    $conn,
                    $resolvedCtx,
                    static fn (): string => 'nested-ok',
                );
            },
            IsolationLevel::Serializable,
        );

        self::assertSame('nested-ok', $result);

        $sqls = array_column($db->executedStatements, 'sql');
        self::assertSame('BEGIN', $sqls[0]);
        self::assertSame('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $sqls[1]);
        self::assertStringContainsString('WITH binding AS', $sqls[2]);
        self::assertSame('SAVEPOINT trans2', $sqls[3]);
        self::assertSame('COMMIT', $sqls[4]);
        self::assertCount(5, $sqls);

        $pidProbeQueries = array_filter(
            $sqls,
            static fn (string $sql): bool => $sql === 'SELECT pg_catalog.pg_backend_pid() AS backend_pid',
        );
        self::assertCount(0, $pidProbeQueries);
    }

    public function test_replaced_pdo_rolls_back_its_original_transaction_and_preserves_the_replacement_work(): void
    {
        $original = new PDO('sqlite::memory:');
        $replacement = new PDO('sqlite::memory:');
        $db = new Connection($original);
        $ctx = $this->makeContext();

        try {
            TenantSqlTransaction::run($db, null, static function () use ($db, $replacement): void {
                $db->setPdo($replacement);
                $db->beginTransaction();
                $replacement->exec('CREATE TABLE replacement_work (id INTEGER)');
            }, customInitializer: static fn (): array => ['context' => $ctx, 'backendPid' => 42]);
            self::fail('Connection replacement committed the original transaction.');
        } catch (TenantConnectionLostException) {
            self::assertFalse($original->inTransaction());
            self::assertTrue($replacement->inTransaction());
            self::assertTrue(TenantSqlTransaction::isPoisoned($original));
            self::assertTrue(TenantSqlTransaction::isPoisoned($replacement));
            $db->commit();
            $stmt = $replacement->query('SELECT name FROM sqlite_master');
            self::assertNotFalse($stmt);
            self::assertSame('replacement_work', $stmt->fetchColumn());
        }
    }

    public function test_failed_rollback_on_replaced_pdo_preserves_the_callback_exception_and_poison(): void
    {
        $original = $this->getMockBuilder(PDO::class)->setConstructorArgs(['sqlite::memory:'])
            ->onlyMethods(['rollBack'])->getMock();
        $original->expects(self::once())->method('rollBack')->willThrowException(new PDOException('Disconnected.'));
        $replacement = new PDO('sqlite::memory:');
        $db = new Connection($original);
        $ctx = $this->makeContext();
        $domainFailure = new RuntimeException('Domain operation failed.');

        $caughtDomain = null;
        try {
            TenantSqlTransaction::run($db, null, static function () use ($db, $replacement, $domainFailure): never {
                $db->setPdo($replacement);
                $db->beginTransaction();
                throw $domainFailure;
            }, customInitializer: static fn (): array => ['context' => $ctx, 'backendPid' => 42]);
        } catch (RuntimeException $error) {
            $caughtDomain = $error;
            self::assertSame($domainFailure, $error);
            self::assertTrue(TenantSqlTransaction::isPoisoned($original));
            self::assertTrue(TenantSqlTransaction::isPoisoned($replacement));
            self::assertTrue($replacement->inTransaction());
            $db->rollBack();
        }
        self::assertSame($domainFailure, $caughtDomain, 'The failed callback returned.');
    }

    public function test_cross_tx_silent_reconnect_on_reused_pdo_detects_pid_change_and_poisons_pdo(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = $this->makeConnection($ctx, $pdo);
        $db->backendPid = 4242;

        // First TX records knownBackendPid = 4242 in WeakMap<PDO, TransportHealth>
        $first = TenantSqlTransaction::run($db, $ctx, static fn (): string => 'tx1', strictBackendAffinity: true);
        self::assertSame('tx1', $first);
        self::assertFalse(TenantSqlTransaction::isPoisoned($pdo));

        // Silent backend PID change on the exact same PDO handle between TX1 and TX2
        $db->backendPid = 9001;

        $caughtDrift = null;
        try {
            TenantSqlTransaction::run(
                $db,
                $ctx,
                fn (): never => self::fail('Callback must not run after silent PID drift.'),
                strictBackendAffinity: true,
            );
        } catch (TenantConnectionLostException $e) {
            $caughtDrift = $e;
            self::assertStringContainsString('4242', $e->getMessage());
            self::assertStringContainsString('9001', $e->getMessage());
            self::assertTrue(TenantSqlTransaction::isPoisoned($pdo));
            self::assertSame(0, $db->transactionLevel());
        }
        self::assertInstanceOf(TenantConnectionLostException::class, $caughtDrift, 'Expected TenantConnectionLostException on silent cross-TX backend PID change.');
    }

    public function test_custom_initializer_and_explicit_assert_same_backend(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = $this->makeConnection($ctx, $pdo);

        $initializerCalled = false;
        $value = TenantSqlTransaction::run(
            $db,
            null,
            static function (ConnectionInterface $conn, ScopeContext $resolved) use ($ctx): string {
                TenantSqlTransaction::assertSameBackend($conn);

                return $resolved->accountId === $ctx->accountId ? 'custom-ok' : 'mismatch';
            },
            customInitializer: static function (PDO $boundPdo) use ($ctx, $pdo, &$initializerCalled): array {
                $initializerCalled = ($boundPdo === $pdo);

                return ['context' => $ctx, 'backendPid' => 4242];
            },
        );

        self::assertTrue($initializerCalled);
        self::assertSame('custom-ok', $value);

        // assertSameBackend() must execute a real pg_backend_pid() query
        $sqls = array_column($db->executedStatements, 'sql');
        self::assertContains('SELECT pg_catalog.pg_backend_pid() AS backend_pid', $sqls);
    }

    public function test_nested_run_with_null_context_and_custom_initializer_is_rejected_before_savepoint(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        $initializerCalled = false;
        $innerCallbackCalled = false;

        try {
            TenantSqlTransaction::run($db, $ctx, static function (ConnectionInterface $conn) use ($ctx, &$initializerCalled, &$innerCallbackCalled): void {
                TenantSqlTransaction::run(
                    $conn,
                    null,
                    static function () use (&$innerCallbackCalled): void {
                        $innerCallbackCalled = true;
                    },
                    customInitializer: static function () use ($ctx, &$initializerCalled): array {
                        $initializerCalled = true;

                        return ['context' => $ctx, 'backendPid' => 4242];
                    },
                );
            });
            self::fail('Expected TenantContextSwitchException for nested null ScopeContext + customInitializer.');
        } catch (TenantContextSwitchException) {
            self::assertFalse($initializerCalled);
            self::assertFalse($innerCallbackCalled);
        }

        // Also reject nested null ScopeContext without customInitializer
        try {
            TenantSqlTransaction::run($db, $ctx, static function (ConnectionInterface $conn) use (&$innerCallbackCalled): void {
                TenantSqlTransaction::run($conn, null, static function () use (&$innerCallbackCalled): void {
                    $innerCallbackCalled = true;
                });
            });
            self::fail('Expected InvalidArgumentException for nested null ScopeContext.');
        } catch (InvalidArgumentException) {
            self::assertFalse($innerCallbackCalled);
        }

        $sqls = array_column($db->executedStatements, 'sql');
        self::assertNotContains('SAVEPOINT trans2', $sqls);
    }

    public function test_connection_without_pdo_preserves_fail_closed_frame_poison_state(): void
    {
        $ctx = $this->makeContext();
        $innerConn = $this->makeConnection($ctx);
        $pdoLessDb = new class($innerConn) extends Connection
        {
            public function __construct(public FakePgConnection $inner)
            {
                parent::__construct(new FakePdo, $inner->getDatabaseName());
            }

            public function getRawPdo(): ?PDO
            {
                return null;
            }

            /** @param array<array-key, mixed> $bindings */
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return $this->inner->selectOne($query, $bindings, $useReadPdo);
            }

            /** @param array<array-key, mixed> $bindings */
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return $this->inner->scalar($query, $bindings, $useReadPdo);
            }

            /**
             * @param  array<array-key, mixed>  $bindings
             * @param  array<array-key, mixed>  $fetchUsing
             * @return array<int, mixed>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return $this->inner->select($query, $bindings, $useReadPdo, $fetchUsing);
            }

            /** @param array<array-key, mixed> $bindings */
            public function insert($query, $bindings = []): bool
            {
                return $this->inner->insert($query, $bindings);
            }

            /** @param array<array-key, mixed> $bindings */
            public function update($query, $bindings = []): int
            {
                return $this->inner->update($query, $bindings);
            }

            /** @param array<array-key, mixed> $bindings */
            public function delete($query, $bindings = []): int
            {
                return $this->inner->delete($query, $bindings);
            }

            /** @param array<array-key, mixed> $bindings */
            public function statement($query, $bindings = []): bool
            {
                return $this->inner->statement($query, $bindings);
            }

            /** @param array<array-key, mixed> $bindings */
            public function affectingStatement($query, $bindings = []): int
            {
                return $this->inner->affectingStatement($query, $bindings);
            }

            public function unprepared($query): bool
            {
                return $this->inner->unprepared($query);
            }

            /**
             * @param  array<array-key, mixed>  $bindings
             * @return array<array-key, mixed>
             */
            public function prepareBindings(array $bindings): array
            {
                return $this->inner->prepareBindings($bindings);
            }

            /** @param  int  $attempts */
            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $this->inner->transaction(fn (): mixed => $callback($this), $attempts);
            }

            public function beginTransaction(): void
            {
                $this->inner->beginTransaction();
            }

            public function commit(): void
            {
                $this->inner->commit();
            }

            public function rollBack($toLevel = null): void
            {
                $this->inner->rollBack($toLevel);
            }

            public function transactionLevel(): int
            {
                return $this->inner->transactionLevel();
            }

            public function getDatabaseName(): string
            {
                return $this->inner->getDatabaseName();
            }
        };

        $originalPid = $innerConn->backendPid;

        try {
            TenantSqlTransaction::run($pdoLessDb, $ctx, function () use ($pdoLessDb, $innerConn, $ctx, $originalPid): void {
                $innerConn->stageWrite('should_not_commit');
                $innerConn->backendPid++;
                try {
                    TenantSqlTransaction::run(
                        $pdoLessDb,
                        $ctx,
                        fn (): never => self::fail('Nested callback should not run after backend PID drift.'),
                        strictPidProbeOnCommit: true,
                    );
                } catch (TenantConnectionLostException) {
                    $innerConn->backendPid = $originalPid;
                }
            });
            self::fail('Expected outer transaction without PDO to stay poisoned and fail closed.');
        } catch (TenantConnectionLostException) {
            self::assertSame([], $innerConn->committedWrites);
            self::assertSame(0, $innerConn->transactionLevel());
        }
    }
}
