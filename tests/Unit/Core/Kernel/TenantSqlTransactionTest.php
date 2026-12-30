<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Database\IsolationLevel;
use FlexCMS\Kernel\Database\TenantBindingMismatchException;
use FlexCMS\Kernel\Database\TenantConnectionLostException;
use FlexCMS\Kernel\Database\TenantContextSwitchException;
use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Kernel\Scope\TenantBindingExpectation;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Unit\Core\Kernel\Support\FakePdo;
use Tests\Unit\Core\Kernel\Support\FakePgConnection;

final class TenantSqlTransactionTest extends TestCase
{
    private function makeContext(
        string $accountId = '0194f3a0-0002-7000-8000-000000000003',
        string $incarnation = '0194f3a0-0003-7000-8000-000000000004',
        string $scopeId = '0194f3a0-0005-7000-8000-000000000006',
        ScopeMode $mode = ScopeMode::Scoped,
        string $actorId = '0194f3a0-0004-7000-8000-000000000005',
        string $roleId = '0194f3a0-0006-7000-8000-000000000007',
        string $roleSlug = 'sales_manager',
        ?int $statementTimeoutMs = null,
    ): ScopeContext {
        return new ScopeContext(
            gucPrefix: 'tenant_ns',
            accountId: $accountId,
            incarnation: $incarnation,
            scopeId: $scopeId,
            scopeMode: $mode,
            visibleScopeIds: [$scopeId],
            actorId: $actorId,
            activeRoleId: $roleId,
            searchPath: SchemaSearchPath::from(['org', 'access', 'ext']),
            extensionGucs: [
                'ext_cell.tenant_id' => $scopeId,
                'ext_cell.optional_empty' => null,
            ],
            activeRoleSlug: $roleSlug,
            binding: new TenantBindingExpectation(
                resourceRef: 'pg:0194f3a0-0001-7000-8000-000000000001',
                incarnation: $incarnation,
                recoveryGeneration: 'abcdef0123456789abcdef0123456789',
            ),
            statementTimeoutMs: $statementTimeoutMs,
        );
    }

    private function makeConnection(ScopeContext $ctx): FakePgConnection
    {
        $db = new FakePgConnection;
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

    public function test_isolation_level_is_executed_strictly_before_1_rtt_cte_without_25001(): void
    {
        $ctx = $this->makeContext(statementTimeoutMs: 350);
        $db = $this->makeConnection($ctx);
        $db->sessionGucs['ext_cell.optional_empty'] = 'stale';

        $observed = [];
        $result = TenantSqlTransaction::run(
            $db,
            $ctx,
            static function (ConnectionInterface $conn) use (&$observed): string {
                self::assertInstanceOf(FakePgConnection::class, $conn);
                $observed['isolation'] = $conn->currentIsolation;
                $observed['gucs'] = $conn->transactionGucs + $conn->sessionGucs;
                $observed['tx_level'] = $conn->transactionLevel();

                return 'ok';
            },
            IsolationLevel::Serializable,
        );

        self::assertSame('ok', $result);
        self::assertSame('serializable', $observed['isolation']);
        self::assertSame(1, $observed['tx_level']);

        // Verify the context CTE follows isolation setup with 0 extra RTT before commit.
        $sqls = array_column($db->executedStatements, 'sql');
        self::assertSame('BEGIN', $sqls[0]);
        self::assertSame('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $sqls[1]);
        self::assertStringContainsString('WITH binding AS', $sqls[2]);
        self::assertSame('COMMIT', $sqls[3]);
        self::assertCount(4, $sqls);

        // Verify all 7 GUCs + search_path + non-null extension GUC + statement_timeout applied in 1 RTT
        /** @var array<string, string> $gucs */
        $gucs = $observed['gucs'];
        self::assertSame('org, access, ext, pg_temp', $gucs['search_path']);
        self::assertSame($ctx->accountId, $gucs['tenant_ns.account_id']);
        self::assertSame($ctx->scopeId, $gucs['tenant_ns.scope_id']);
        self::assertSame('scoped', $gucs['tenant_ns.scope_mode']);
        self::assertSame('{'.$ctx->scopeId.'}', $gucs['tenant_ns.visible_scope_ids']);
        self::assertSame($ctx->actorId, $gucs['tenant_ns.actor_id']);
        self::assertSame($ctx->activeRoleId, $gucs['tenant_ns.active_role_id']);
        self::assertSame('sales_manager', $gucs['tenant_ns.active_role_slug']);
        self::assertSame($ctx->scopeId, $gucs['ext_cell.tenant_id']);
        self::assertSame('', $gucs['ext_cell.optional_empty']);
        self::assertSame('350', $gucs['statement_timeout']);

        // GUC state cleared after commit
        self::assertSame([], $db->transactionGucs);
        self::assertSame(0, $db->transactionLevel());
    }

    public function test_read_only_transaction_sets_isolation_and_read_only_before_cte(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        $res = TenantSqlTransaction::readOnly($db, $ctx, static fn (): int => 42, IsolationLevel::RepeatableRead);
        self::assertSame(42, $res);

        $sqls = array_column($db->executedStatements, 'sql');
        self::assertSame('BEGIN', $sqls[0]);
        self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY', $sqls[1]);
        self::assertStringContainsString('WITH binding AS', $sqls[2]);
        self::assertSame('COMMIT', $sqls[3]);
        self::assertCount(4, $sqls);
    }

    public function test_nested_read_only_call_inside_writable_transaction_refuses_entry(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        $this->expectException(TenantContextSwitchException::class);
        TenantSqlTransaction::run($db, $ctx, function () use ($db, $ctx): void {
            TenantSqlTransaction::readOnly($db, $ctx, fn (): never => self::fail('Read-only callback ran inside a writable transaction.'));
        }, IsolationLevel::RepeatableRead);
    }

    public function test_nested_run_with_identical_context_uses_savepoint_and_preserves_outer_tx_on_inner_rollback(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        TenantSqlTransaction::run($db, $ctx, function (ConnectionInterface $conn) use ($ctx): void {
            self::assertInstanceOf(FakePgConnection::class, $conn);
            $conn->stageWrite('outer_write');

            try {
                TenantSqlTransaction::run($conn, $ctx, function (ConnectionInterface $innerConn): never {
                    self::assertInstanceOf(FakePgConnection::class, $innerConn);
                    self::assertSame(2, $innerConn->transactionLevel());
                    $innerConn->stageWrite('inner_aborted_write');
                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException $e) {
                self::assertSame('inner failure', $e->getMessage());
            }

            // Outer transaction still active at level 1 and ready to commit
            self::assertSame(1, $conn->transactionLevel());
            $conn->stageWrite('outer_after_inner_rollback');
        });

        self::assertSame(['outer_write', 'outer_after_inner_rollback'], $db->committedWrites);
        $sqls = array_column($db->executedStatements, 'sql');
        self::assertContains('SAVEPOINT trans2', $sqls);
        self::assertContains('ROLLBACK TO SAVEPOINT trans2', $sqls);
        self::assertSame('COMMIT', $sqls[count($sqls) - 1]);
    }

    public function test_nested_context_switch_throws_logic_exception_immediately(): void
    {
        $ctx1 = $this->makeContext(scopeId: '0194f3a0-0005-7000-8000-000000000006', roleId: '0194f3a0-0006-7000-8000-000000000007', roleSlug: 'manager');
        $diffScope = $this->makeContext(scopeId: '0194f3a0-0005-7000-8000-000000000099', roleId: '0194f3a0-0006-7000-8000-000000000007', roleSlug: 'manager');
        $diffRole = $this->makeContext(scopeId: '0194f3a0-0005-7000-8000-000000000006', roleId: '0194f3a0-0006-7000-8000-000000000088', roleSlug: 'admin');

        foreach ([$diffScope, $diffRole] as $idx => $switchedCtx) {
            $db = $this->makeConnection($ctx1);
            $innerRan = false;

            try {
                TenantSqlTransaction::run($db, $ctx1, static function (ConnectionInterface $conn) use ($switchedCtx, &$innerRan): void {
                    TenantSqlTransaction::run($conn, $switchedCtx, static function () use (&$innerRan): void {
                        $innerRan = true;
                    });
                });
                self::fail("Case {$idx}: expected TenantContextSwitchException.");
            } catch (TenantContextSwitchException $e) {
                self::assertInstanceOf(LogicException::class, $e);
                self::assertFalse($innerRan);
            }

            self::assertSame(0, $db->transactionLevel());
        }
    }

    public function test_unmanaged_outer_transaction_refuses_entry(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);
        $db->beginTransaction();

        try {
            TenantSqlTransaction::run($db, $ctx, static fn (): string => 'never');
            self::fail('Expected TenantContextSwitchException on unmanaged transaction.');
        } catch (TenantContextSwitchException $e) {
            self::assertInstanceOf(LogicException::class, $e);
        } finally {
            $db->rollBack();
        }
    }

    public function test_binding_incarnation_mismatch_rolls_back_before_callback_runs(): void
    {
        $ctx = $this->makeContext(incarnation: '0194f3a0-0003-7000-8000-000000000004');
        $db = $this->makeConnection($ctx);
        self::assertNotNull($db->tenantBinding);
        $db->tenantBinding = [...$db->tenantBinding, 'incarnation' => '0194f3a0-0003-7000-8000-000000009999'];

        $callbackExecuted = false;
        try {
            TenantSqlTransaction::run($db, $ctx, static function () use (&$callbackExecuted): void {
                $callbackExecuted = true;
            });
            self::fail('Expected TenantBindingMismatchException.');
        } catch (TenantBindingMismatchException) {
            self::assertFalse($callbackExecuted);
        }

        $sqls = array_column($db->executedStatements, 'sql');
        self::assertSame('ROLLBACK', $sqls[count($sqls) - 1]);
        self::assertSame(0, $db->transactionLevel());
    }

    public function test_mid_transaction_pdo_reconnect_and_backend_pid_drift_fail_closed(): void
    {
        // Case 1: PDO object identity replaced mid-transaction
        $ctx = $this->makeContext();
        $db1 = $this->makeConnection($ctx);

        try {
            TenantSqlTransaction::run($db1, $ctx, static function (ConnectionInterface $conn): void {
                self::assertInstanceOf(FakePgConnection::class, $conn);
                $conn->stageWrite('should_not_commit');
                $conn->simulateReconnect(new FakePdo);
            });
            self::fail('Expected TenantConnectionLostException on PDO replacement.');
        } catch (TenantConnectionLostException) {
            self::assertSame([], $db1->committedWrites);
        }

        // Case 2: pg_backend_pid() drift detected when strict PID probe is enabled
        $db2 = $this->makeConnection($ctx);
        try {
            TenantSqlTransaction::run(
                $db2,
                $ctx,
                static function (ConnectionInterface $conn): void {
                    self::assertInstanceOf(FakePgConnection::class, $conn);
                    $conn->backendPid = 9999;
                },
                strictPidProbeOnCommit: true,
            );
            self::fail('Expected TenantConnectionLostException on backend PID drift.');
        } catch (TenantConnectionLostException) {
            self::assertSame(0, $db2->transactionLevel());
        }
    }

    public function test_caught_nested_backend_loss_poisons_outer_transaction(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);
        $originalPid = $db->backendPid;

        try {
            TenantSqlTransaction::run($db, $ctx, function () use ($db, $ctx, $originalPid): void {
                $db->stageWrite('should_not_commit');
                $db->backendPid++;
                try {
                    TenantSqlTransaction::run(
                        $db,
                        $ctx,
                        fn (): never => self::fail('Nested callback ran on a different backend.'),
                        strictPidProbeOnCommit: true,
                    );
                } catch (TenantConnectionLostException) {
                    $db->backendPid = $originalPid;
                }
            });
            self::fail('Expected outer transaction to stay poisoned.');
        } catch (TenantConnectionLostException) {
            self::assertSame([], $db->committedWrites);
            self::assertSame(0, $db->transactionLevel());
        }
    }

    public function test_cross_tx_backend_pid_change_passes_without_poisoning_when_strict_backend_affinity_is_false(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = new FakePgConnection($pdo);
        $db->tenantBinding = [
            'singleton' => true,
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $ctx->binding instanceof TenantBindingExpectation ? $ctx->binding->resourceRef : 'pg:default',
            'incarnation' => $ctx->incarnation,
            'recovery_generation' => $ctx->binding instanceof TenantBindingExpectation ? ($ctx->binding->recoveryGeneration ?? 'abcdef0123456789abcdef0123456789') : 'abcdef0123456789abcdef0123456789',
        ];
        $db->backendPid = 4242;

        // Default strictBackendAffinity=false supports PgBouncer transaction pooling.
        $first = TenantSqlTransaction::run($db, $ctx, static fn (): string => 'tx1');
        self::assertSame('tx1', $first);
        self::assertFalse(TenantSqlTransaction::isPoisoned($pdo));

        $db->backendPid = 9001;
        $second = TenantSqlTransaction::run($db, $ctx, static fn (): string => 'tx2');
        self::assertSame('tx2', $second);
        self::assertFalse(TenantSqlTransaction::isPoisoned($pdo));
    }

    public function test_cross_tx_backend_pid_change_poisons_pdo_when_strict_backend_affinity_is_true(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = new FakePgConnection($pdo);
        $db->tenantBinding = [
            'singleton' => true,
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $ctx->binding instanceof TenantBindingExpectation ? $ctx->binding->resourceRef : 'pg:default',
            'incarnation' => $ctx->incarnation,
            'recovery_generation' => $ctx->binding instanceof TenantBindingExpectation ? ($ctx->binding->recoveryGeneration ?? 'abcdef0123456789abcdef0123456789') : 'abcdef0123456789abcdef0123456789',
        ];
        $db->backendPid = 4242;

        $first = TenantSqlTransaction::run($db, $ctx, static fn (): string => 'tx1', strictBackendAffinity: true);
        self::assertSame('tx1', $first);
        self::assertFalse(TenantSqlTransaction::isPoisoned($pdo));

        $db->backendPid = 9001;
        $caughtStrict = null;
        try {
            TenantSqlTransaction::run(
                $db,
                $ctx,
                fn (): never => self::fail('Callback must not run when strictBackendAffinity rejects PID change.'),
                strictBackendAffinity: true,
            );
        } catch (TenantConnectionLostException $e) {
            $caughtStrict = $e;
            self::assertTrue(TenantSqlTransaction::isPoisoned($pdo));
        }
        self::assertInstanceOf(TenantConnectionLostException::class, $caughtStrict, 'Expected TenantConnectionLostException when strictBackendAffinity=true.');
    }
}
