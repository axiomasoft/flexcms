<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Database\FlexTenantMigration;
use FlexCMS\Kernel\Database\MigrationDownGuard;
use FlexCMS\Kernel\Database\MigrationDownGuardConfig;
use FlexCMS\Kernel\Database\RlsPolicyBuilder;
use FlexCMS\Kernel\Database\UnsafeMigrationDownException;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Core\Kernel\Support\FakePgConnection;

final class FlexTenantMigrationAndRlsBuilderTest extends TestCase
{
    public function test_uuid_array_guc_is_a_scalar_array_operand_for_any(): void
    {
        $array = RlsPolicyBuilder::gucUuidArrayExpr('tenant.visible_ids');
        self::assertStringEndsWith(')::uuid[]', $array);
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (is_string($dsn) && $dsn !== '') {
            $pgUser = getenv('FLEXCRM_TEST_PG_USER');
            $pgPass = getenv('FLEXCRM_TEST_PG_PASSWORD');
            $pdo = new \PDO($dsn, $pgUser !== false && $pgUser !== '' ? $pgUser : null, $pgPass !== false && $pgPass !== '' ? $pgPass : null);
            $uuid = '01960000-0000-7000-8000-000000000042';
            $set = $pdo->prepare("SELECT pg_catalog.set_config('tenant.visible_ids', ?, false)");
            $check = $pdo->prepare("SELECT ?::uuid = ANY ({$array})");
            self::assertNotFalse($set);
            self::assertNotFalse($check);
            foreach (['{'.$uuid.'}' => true, '{}' => false, '' => false] as $visible => $expected) {
                $set->execute([$visible]);
                $check->execute([$uuid]);
                self::assertSame($expected, $check->fetchColumn());
            }
        }
    }

    public function test_rls_policy_builder_generates_enable_force_and_four_initplan_policies_without_for_all(): void
    {
        $statements = RlsPolicyBuilder::enforceScopedRls(
            schema: 'sales',
            table: 'deals',
            scopeColumn: 'tenant_scope_id',
            activeScopeGuc: 'tenant.active_scope_id',
            visibleScopesGuc: 'tenant.visible_scope_ids',
            modeGuc: 'tenant.scope_mode',
        );

        self::assertCount(6, $statements);
        self::assertSame('ALTER TABLE "sales"."deals" ENABLE ROW LEVEL SECURITY;', $statements[0]);
        self::assertSame('ALTER TABLE "sales"."deals" FORCE ROW LEVEL SECURITY;', $statements[1]);

        self::assertStringContainsString('FOR SELECT USING', $statements[2]);
        self::assertStringContainsString('FOR INSERT WITH CHECK', $statements[3]);
        self::assertStringContainsString('FOR UPDATE USING', $statements[4]);
        self::assertStringContainsString('WITH CHECK', $statements[4]);
        self::assertStringContainsString('FOR DELETE USING', $statements[5]);

        $expectedUuidInitPlan = "(SELECT NULLIF(pg_catalog.current_setting('tenant.active_scope_id', true), '')::uuid)";
        self::assertStringContainsString($expectedUuidInitPlan, $statements[2]);
        self::assertStringContainsString($expectedUuidInitPlan, $statements[3]);
        self::assertStringContainsString($expectedUuidInitPlan, $statements[4]);
        self::assertStringContainsString($expectedUuidInitPlan, $statements[5]);

        // Visible-scope array reader casts PG array literals '{a,b}' directly and explicitly casts scalar subquery to uuid[]
        self::assertStringContainsString(
            "ANY((SELECT COALESCE(NULLIF(pg_catalog.current_setting('tenant.visible_scope_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])",
            $statements[2],
        );
        self::assertStringNotContainsString('pg_catalog.nullif', implode("\n", $statements));
        self::assertStringNotContainsString('string_to_array', implode("\n", $statements));

        // FOR UPDATE must use write predicate in BOTH USING and WITH CHECK (no broad read predicate)
        self::assertSame(
            'CREATE POLICY "deals_update" ON "sales"."deals" FOR UPDATE USING ("tenant_scope_id" = '.$expectedUuidInitPlan.') WITH CHECK ("tenant_scope_id" = '.$expectedUuidInitPlan.');',
            $statements[4],
        );

        // Visibility function form also casts scalar subquery to ::uuid[]
        $fnStatements = RlsPolicyBuilder::enforceScopedRls(
            schema: 'sales',
            table: 'deals',
            scopeColumn: 'tenant_scope_id',
            activeScopeGuc: 'tenant.active_scope_id',
            visibleScopesGuc: 'tenant.visible_scope_ids',
            modeGuc: 'tenant.scope_mode',
            visibleScopesFunctionCall: 'org.resolve_visible_scopes_v1()',
        );
        self::assertStringContainsString('ANY((SELECT org.resolve_visible_scopes_v1())::uuid[])', $fnStatements[2]);

        $joined = implode("\n", $statements);
        self::assertStringNotContainsString('FOR ALL', $joined);

        // Alias method must produce identical parameterized DDL
        $aliasStatements = RlsPolicyBuilder::enforceCompanyScopedRls(
            schema: 'sales',
            table: 'deals',
            scopeColumn: 'tenant_scope_id',
            activeScopeGuc: 'tenant.active_scope_id',
            visibleScopesGuc: 'tenant.visible_scope_ids',
            modeGuc: 'tenant.scope_mode',
        );
        self::assertSame($statements, $aliasStatements);

        // Nullable scope requires an initialized active-scope or mode context before allowing writes to NULL-scoped rows
        $nullableStatements = RlsPolicyBuilder::enforceScopedRls(
            schema: 'sales',
            table: 'notes',
            scopeColumn: 'tenant_scope_id',
            activeScopeGuc: 'tenant.active_scope_id',
            visibleScopesGuc: 'tenant.visible_scope_ids',
            modeGuc: 'tenant.scope_mode',
            nullableScope: true,
        );
        self::assertStringContainsString('"tenant_scope_id" IS NULL', $nullableStatements[2]);
        self::assertStringContainsString('IS NOT DISTINCT FROM', $nullableStatements[3]);
        self::assertStringContainsString(
            "(SELECT NULLIF(pg_catalog.current_setting('tenant.active_scope_id', true), '')::uuid) IS NOT NULL OR (SELECT NULLIF(pg_catalog.current_setting('tenant.scope_mode', true), '')) IS NOT NULL",
            $nullableStatements[3],
        );
        self::assertStringContainsString('IS NOT DISTINCT FROM', $nullableStatements[4]);
    }

    public function test_rls_policy_builder_rejects_sql_injection_in_identifiers_and_gucs(): void
    {
        $invalidCalls = [
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales; DROP TABLE x', 'deals', 'scope_id', 'app.a', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals"--', 'scope_id', 'app.a', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id OR 1=1', 'app.a', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', "app.a'); DROP TABLE x;--", 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', 'no_dot_guc', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', 'app.a', 'app.v', 'app.m', false, null, 'bad_fn(1)'),
            // visibleScopesGuc must still be validated even when a visibility function is supplied
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', 'app.a', 'invalid_visible_guc', 'app.m', false, null, 'org.resolve_visible_scopes_v1()'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', 'app.a', "app.v'); DROP TABLE x;--", 'app.m', false, null, 'org.resolve_visible_scopes_v1()'),
        ];

        foreach ($invalidCalls as $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException for unsafe identifier or GUC.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_flex_tenant_migration_allows_tenant_and_template_dbs_and_switches_local_role(): void
    {
        foreach (['acc_0123456789abcdef' => null, 'template_flexcrm_v1' => null, 'template_flexcrm_v4_build' => 'template_flexcrm_v4'] as $allowedDb => $publishedTemplate) {
            $db = new FakePgConnection;
            $db->databaseName = $allowedDb;

            $migration = new class($db) extends FlexTenantMigration
            {
                public bool $flag = false;

                public function __construct(
                    private readonly ConnectionInterface $conn,
                ) {}

                protected function ownerRole(): string
                {
                    return 'sales_owner';
                }

                protected function targetSchema(): string
                {
                    return 'sales';
                }

                protected function resolveTenantConnection(): ConnectionInterface
                {
                    return $this->conn;
                }

                protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
                {
                    $this->flag = true;
                    $rls->applyScopedRls(
                        table: 'deals',
                        scopeColumn: 'scope_id',
                        activeScopeGuc: 'tenant.scope_id',
                        visibleScopesGuc: 'tenant.visible_scope_ids',
                        modeGuc: 'tenant.scope_mode',
                    );
                }

                protected function downTenant(ConnectionInterface $db): void
                {
                    $db->statement('DROP TABLE IF EXISTS "sales"."deals"');
                }
            };

            $migration->up($publishedTemplate);

            self::assertTrue($migration->flag);
            if ($publishedTemplate !== null) {
                foreach ([null, 'template_flexcrm_v5', 'acc_0123456789abcdef'] as $otherTarget) {
                    $migration->flag = false;
                    $caught = null;
                    try {
                        $migration->up($otherTarget);
                    } catch (LogicException $e) {
                        $caught = $e;
                    }
                    self::assertInstanceOf(LogicException::class, $caught, 'A staging migration requires its exact published template.');
                    self::assertFalse($migration->flag);
                }
            }
            $sqls = array_column($db->executedStatements, 'sql');
            self::assertSame(
                "SELECT pg_catalog.set_config('role', CAST(? AS text), true), pg_catalog.set_config('lock_timeout', CAST(? AS text), true), pg_catalog.set_config('statement_timeout', CAST(? AS text), true)",
                $sqls[0],
            );
            self::assertSame(['sales_owner', '5s', '60s'], $db->executedStatements[0]['bindings']);
            self::assertSame('ALTER TABLE "sales"."deals" ENABLE ROW LEVEL SECURITY;', $sqls[1]);
            self::assertSame('ALTER TABLE "sales"."deals" FORCE ROW LEVEL SECURITY;', $sqls[2]);

            // Manifest-specified timeouts via withTimeouts() must be preserved instead of hardcoded 5s/60s.
            $dbCustom = new FakePgConnection;
            $dbCustom->databaseName = $allowedDb;
            $ranCustom = false;
            $customMigration = new class($dbCustom, $ranCustom) extends FlexTenantMigration
            {
                public function __construct(
                    private readonly ConnectionInterface $conn,
                    private bool &$flag,
                ) {}

                protected function ownerRole(): string
                {
                    return 'sales_owner';
                }

                protected function targetSchema(): string
                {
                    return 'sales';
                }

                protected function resolveTenantConnection(): ConnectionInterface
                {
                    return $this->conn;
                }

                protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
                {
                    $this->flag = true;
                }

                protected function downTenant(ConnectionInterface $db): void {}
            };
            $customMigration->withTimeouts(2000, 180000);
            $customMigration->up($publishedTemplate);
            self::assertTrue($ranCustom);
            $customSqls = array_column($dbCustom->executedStatements, 'sql');
            self::assertSame(
                "SELECT pg_catalog.set_config('role', CAST(? AS text), true), pg_catalog.set_config('lock_timeout', CAST(? AS text), true), pg_catalog.set_config('statement_timeout', CAST(? AS text), true)",
                $customSqls[0],
            );
            self::assertSame(['sales_owner', '2000ms', '180000ms'], $dbCustom->executedStatements[0]['bindings']);
        }
    }

    public function test_nontransactional_migration_sets_and_resets_session_guards_in_one_round_trip_each(): void
    {
        $db = new FakePgConnection;
        $db->databaseName = 'acc_0123456789abcdef';
        $migration = new class($db) extends FlexTenantMigration
        {
            public function __construct(private readonly ConnectionInterface $conn) {}

            protected function ownerRole(): string
            {
                return 'sales_owner';
            }

            protected function targetSchema(): string
            {
                return 'sales';
            }

            protected function resolveTenantConnection(): ConnectionInterface
            {
                return $this->conn;
            }

            protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
            {
                $db->statement('CREATE TABLE "sales"."deals" (id int)');
            }

            protected function downTenant(ConnectionInterface $db): void {}
        };
        $migration->withinTransaction = false;
        $migration->up();

        $sqls = array_column($db->executedStatements, 'sql');
        self::assertSame(
            "SELECT pg_catalog.set_config('role', CAST(? AS text), false), pg_catalog.set_config('lock_timeout', CAST(? AS text), false), pg_catalog.set_config('statement_timeout', CAST(? AS text), false)",
            $sqls[0],
        );
        self::assertSame(['sales_owner', '5s', '60s'], $db->executedStatements[0]['bindings']);
        self::assertSame('CREATE TABLE "sales"."deals" (id int)', $sqls[1]);
        self::assertSame('RESET statement_timeout; RESET lock_timeout; RESET ROLE', $sqls[2]);
        self::assertCount(3, $sqls);
    }

    public function test_flex_tenant_migration_rejects_control_or_system_databases_and_non_null_connection(): void
    {
        foreach (['postgres', 'flexcrm_control', 'control_test_42', 'app_test_11223344_acc'] as $forbiddenDb) {
            $db = new FakePgConnection;
            $db->databaseName = $forbiddenDb;

            $migration = new class($db) extends FlexTenantMigration
            {
                public function __construct(private readonly ConnectionInterface $conn) {}

                protected function ownerRole(): string
                {
                    return 'sales_owner';
                }

                protected function targetSchema(): string
                {
                    return 'sales';
                }

                protected function resolveTenantConnection(): ConnectionInterface
                {
                    return $this->conn;
                }

                protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void {}

                protected function downTenant(ConnectionInterface $db): void {}
            };

            try {
                $migration->up();
                self::fail("Expected LogicException for non-tenant database {$forbiddenDb}.");
            } catch (LogicException $e) {
                self::assertStringContainsString($forbiddenDb, $e->getMessage());
            }
        }

        // Non-null $connection override must be rejected
        $db = new FakePgConnection;
        $db->databaseName = 'acc_0123456789abcdef';
        $badConnMigration = new class($db) extends FlexTenantMigration
        {
            protected $connection = 'pgsql';

            public function __construct(private readonly ConnectionInterface $conn) {}

            protected function ownerRole(): string
            {
                return 'sales_owner';
            }

            protected function targetSchema(): string
            {
                return 'sales';
            }

            protected function resolveTenantConnection(): ConnectionInterface
            {
                return $this->conn;
            }

            protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void {}

            protected function downTenant(ConnectionInterface $db): void {}
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('$connection must remain null');
        $badConnMigration->up();
    }

    public function test_flex_tenant_migration_resolves_active_migrator_connection_and_calls_down_guard_directly(): void
    {
        $migratorConn = new FakePgConnection;
        $migratorConn->databaseName = 'template_flexcrm_v2';
        $wrongDefaultConn = new FakePgConnection;
        $wrongDefaultConn->databaseName = 'acc_ffffffffffffffff';

        $previousContainer = Container::getInstance();
        $container = new Container;
        $container->instance('migrator', new class($migratorConn)
        {
            public ?string $resolvedWith = null;

            public function __construct(private readonly ConnectionInterface $conn) {}

            public function resolveConnection(?string $connection): ConnectionInterface
            {
                $this->resolvedWith = $connection;

                return $this->conn;
            }

            public function getConnection(): string
            {
                return 'tenant_custom';
            }
        });
        $container->instance('db', new class($wrongDefaultConn)
        {
            public function __construct(private readonly ConnectionInterface $conn) {}

            public function connection(?string $name = null): ConnectionInterface
            {
                return $this->conn;
            }

            public function getDefaultConnection(): string
            {
                return 'tenant_default';
            }
        });
        Container::setInstance($container);

        $ranUpOnExpectedConn = false;
        try {
            $migration = new class($ranUpOnExpectedConn) extends FlexTenantMigration
            {
                public function __construct(private bool &$flag) {}

                protected function ownerRole(): string
                {
                    return 'sales_owner';
                }

                protected function targetSchema(): string
                {
                    return 'sales';
                }

                protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
                {
                    $this->flag = ($db->getDatabaseName() === 'template_flexcrm_v2');
                }

                protected function downTenant(ConnectionInterface $db): void
                {
                    $db->statement('DROP TABLE IF EXISTS "sales"."deals"');
                }
            };

            $migration->up();
            self::assertTrue($ranUpOnExpectedConn);
            self::assertSame([], $wrongDefaultConn->executedStatements);
            self::assertSame(
                "SELECT pg_catalog.set_config('role', CAST(? AS text), true), pg_catalog.set_config('lock_timeout', CAST(? AS text), true), pg_catalog.set_config('statement_timeout', CAST(? AS text), true)",
                $migratorConn->executedStatements[0]['sql'],
            );

            // Subclass cannot override or bypass MigrationDownGuard inside final down()
            MigrationDownGuard::configureDefault(new MigrationDownGuardConfig(
                prefix: 'app',
                runIdEnvVar: 'FLEX_TEST_RUN_ID',
                allowedHostsEnvVar: 'FLEX_TEST_HOSTS',
                confirmDbEnvVar: 'FLEX_TEST_CONFIRM',
            ));
            try {
                $this->expectException(UnsafeMigrationDownException::class);
                $this->expectExceptionCode(99);
                $migration->down();
            } finally {
                MigrationDownGuard::configureDefault(null);
            }
        } finally {
            Container::setInstance($previousContainer);
        }
    }
}
