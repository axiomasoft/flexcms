<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class AuditDualIdentityTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'p03_audit_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}");
        $conn->statement(<<<'SQL'
            CREATE TABLE sys_audit_log (
                id uuid PRIMARY KEY,
                occurred_at timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                actor_type varchar(16) NOT NULL,
                actor_kind varchar(32) NOT NULL DEFAULT 'staff',
                actor_id uuid NULL,
                agent_client_id varchar(128) NULL,
                delegating_user_id uuid NULL,
                workspace_id uuid NULL,
                entity_type varchar(64) NULL,
                entity_id uuid NULL,
                action varchar(64) NOT NULL,
                changes jsonb NULL,
                context jsonb NOT NULL DEFAULT '{}'::jsonb,
                created_at timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                seq bigserial,
                CONSTRAINT sys_audit_log_actor_ck CHECK (actor_type IN ('user','agent','ai_agent','api_key','system','support')),
                CONSTRAINT sys_audit_log_actor_kind_ck CHECK (actor_kind IN ('staff','customer','guest','api_key','service','ai_agent','system','support')),
                CONSTRAINT sys_audit_log_ai_dual_identity_ck CHECK ((actor_kind = 'ai_agent') = (agent_client_id IS NOT NULL AND delegating_user_id IS NOT NULL))
            )
            SQL);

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

    public function test_pg_check_enforces_dual_identity_for_ai_agent(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        // Valid AI agent record with both agent_client_id and delegating_user_id succeeds.
        $conn->insert(
            <<<'SQL'
            INSERT INTO sys_audit_log (id, actor_type, actor_kind, agent_client_id, delegating_user_id, action)
            VALUES (?::uuid, 'ai_agent', 'ai_agent', ?, ?::uuid, ?)
            SQL,
            [
                '01950000-0000-7000-8000-000000000001',
                'mcp-editor-bot',
                '01950000-0000-7000-8000-000000000777',
                'cms.draft.create',
            ],
        );

        // Missing agent_client_id MUST be rejected by PostgreSQL CHECK constraint.
        try {
            $conn->insert(
                <<<'SQL'
                INSERT INTO sys_audit_log (id, actor_type, actor_kind, agent_client_id, delegating_user_id, action)
                VALUES (?::uuid, 'ai_agent', 'ai_agent', NULL, ?::uuid, ?)
                SQL,
                [
                    '01950000-0000-7000-8000-000000000002',
                    '01950000-0000-7000-8000-000000000777',
                    'cms.draft.create',
                ],
            );
            self::fail('Expected QueryException for ai_agent without agent_client_id.');
        } catch (QueryException $e) {
            self::assertStringContainsString('sys_audit_log_ai_dual_identity_ck', $e->getMessage());
        }

        // Missing delegating_user_id MUST also be rejected by PostgreSQL CHECK constraint.
        try {
            $conn->insert(
                <<<'SQL'
                INSERT INTO sys_audit_log (id, actor_type, actor_kind, agent_client_id, delegating_user_id, action)
                VALUES (?::uuid, 'ai_agent', 'ai_agent', ?, NULL, ?)
                SQL,
                [
                    '01950000-0000-7000-8000-000000000003',
                    'mcp-editor-bot',
                    'cms.draft.create',
                ],
            );
            self::fail('Expected QueryException for ai_agent without delegating_user_id.');
        } catch (QueryException $e) {
            self::assertStringContainsString('sys_audit_log_ai_dual_identity_ck', $e->getMessage());
        }
    }
}
