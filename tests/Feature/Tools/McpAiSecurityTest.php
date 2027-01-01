<?php

declare(strict_types=1);

namespace Tests\Feature\Tools;

use Flex\Access\Enums\PrincipalKind;
use Flex\Tools\Attributes\McpExposure;
use Flex\Tools\Attributes\ToolAnnotations;
use Flex\Tools\Exceptions\AiActionForbiddenException;
use Flex\Tools\Internal\AiAgentPolicyGuard;
use Flex\Tools\Mcp\Laravel\ElicitationUrlIssuer;
use Flex\Workflow\Approvals\ApprovalBatchException;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\TestEnvironment;

final class McpAiSecurityTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'p03_mcp_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}");
        $conn->statement(<<<'SQL'
            CREATE TABLE sys_workflow_approvals (
                id                 uuid PRIMARY KEY,
                installation_id    uuid NOT NULL,
                scope_type         varchar(32) COLLATE "C" NOT NULL,
                scope_id           uuid NOT NULL,
                batch_key          varchar(128) COLLATE "C" NOT NULL,
                status             varchar(16) NOT NULL,
                requested_by       uuid NOT NULL,
                agent_client_id    varchar(128) NULL,
                decided_by         uuid NULL,
                elicitation_token  char(64) NULL,
                payload_hash       char(64) NOT NULL,
                items              jsonb NOT NULL,
                expires_at         timestamptz(6) NOT NULL,
                created_at         timestamptz(6) NOT NULL,
                decided_at         timestamptz(6) NULL,
                CONSTRAINT sys_workflow_approvals_ck CHECK (
                    status IN ('pending', 'approved', 'rejected', 'expired', 'executed')
                    AND payload_hash ~ '^[0-9a-f]{64}$'
                    AND (jsonb_typeof(items) = 'array') IS TRUE
                    AND (status = 'pending' OR decided_at IS NOT NULL)
                )
            )
            SQL);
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

    public function test_ai_agent_forbidden_categories_match_golden_vector_and_return_rfc9457_403(): void
    {
        $vectorPath = dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/operation-and-mcp.json';
        /** @var array{mcpCall: array{forbiddenCategories: list<string>, tool: string, annotations: array<string, bool>, auditIdentity: array{actorKind: string, agentClientId: string, delegatingUserId: string}}} $vector */
        $vector = json_decode((string) file_get_contents($vectorPath), true, flags: JSON_THROW_ON_ERROR);
        $guard = new AiAgentPolicyGuard;

        self::assertSame($vector['mcpCall']['forbiddenCategories'], AiAgentPolicyGuard::FORBIDDEN_CATEGORIES);

        foreach ($vector['mcpCall']['forbiddenCategories'] as $category) {
            try {
                $guard->assertAllowed(
                    principalKind: PrincipalKind::AiAgent,
                    category: $category,
                    instance: '/mcp/v1/tools/call',
                    correlationId: '01950000-0000-7000-8000-000000009999',
                );
                self::fail("Expected AiActionForbiddenException for category {$category}.");
            } catch (AiActionForbiddenException $e) {
                $problem = $e->toProblemDetails();
                self::assertSame(403, $problem['status']);
                self::assertSame('ai_action_forbidden', $problem['code']);
                self::assertSame('urn:flexcms:problem:ai-action-forbidden', $problem['type']);
                self::assertSame('/mcp/v1/tools/call', $problem['instance']);
            }
        }

        // Safe draft category is allowed for AiAgent.
        $guard->assertAllowed(PrincipalKind::AiAgent, 'draft');
        // Staff user is not blocked by AiAgent stop-list.
        $guard->assertAllowed(PrincipalKind::Staff, 'publish');
    }

    public function test_mcp_exposure_opt_in_url_mode_elicitation_and_dual_identity_audit(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        $exposed = new #[McpExposure(
            toolName: 'cms.draft.create',
            category: 'draft',
            annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false), description: 'Create draft', requiresElicitation: true, )] class {};

        $hidden = new class {};

        self::assertNotEmpty((new ReflectionClass($exposed))->getAttributes(McpExposure::class));
        self::assertSame([], (new ReflectionClass($hidden))->getAttributes(McpExposure::class));

        $issuer = new ElicitationUrlIssuer($conn);
        $elicitation = $issuer->issueForBatch(
            installationId: '01950000-0000-7000-8000-000000000001',
            scopeType: 'site',
            scopeId: '01950000-0000-7000-8000-000000000100',
            batchKey: 'batch-001',
            requestedBy: '01950000-0000-7000-8000-000000000777',
            agentClientId: 'mcp-editor-bot',
            items: [['op' => 'cms.draft.create', 'id' => 'draft-1']],
        );

        self::assertSame('url', $elicitation['mode']);
        self::assertSame('pending', $elicitation['status']);
        self::assertStringStartsWith('/admin/approvals/', $elicitation['url']);
        self::assertStringContainsString('token='.$elicitation['elicitationToken'], $elicitation['url']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $elicitation['payloadHash']);

        // Only SHA-256 digest is persisted in sys_workflow_approvals.
        $storedToken = $conn->table('sys_workflow_approvals')->where('id', $elicitation['batchId'])->value('elicitation_token');
        self::assertSame(hash('sha256', $elicitation['elicitationToken']), $storedToken);
        self::assertNotSame($elicitation['elicitationToken'], $storedToken);

        // ApprovalBatchRepository finds, approves, and consumes the batch exactly once.
        $approvals = new ApprovalBatchRepository($conn);
        $found = $approvals->findByToken($elicitation['elicitationToken']);
        self::assertNotNull($found);
        self::assertSame('pending', $found->status);
        self::assertNull($found->elicitationToken);
        $approvals->approve($found->id, '01950000-0000-7000-8000-000000000777');
        $after = $approvals->findByToken($elicitation['elicitationToken']);
        self::assertNotNull($after);
        self::assertSame('approved', $after->status);
        $consumed = $approvals->consume(
            batchId: $after->id,
            payloadHash: $elicitation['payloadHash'],
            installationId: '01950000-0000-7000-8000-000000000001',
            scopeType: 'site',
            scopeId: '01950000-0000-7000-8000-000000000100',
        );
        self::assertSame('executed', $consumed->status);
        try {
            $approvals->consume(
                batchId: $after->id,
                payloadHash: $elicitation['payloadHash'],
                installationId: '01950000-0000-7000-8000-000000000001',
                scopeType: 'site',
                scopeId: '01950000-0000-7000-8000-000000000100',
            );
            self::fail('Expected duplicate consumption to fail.');
        } catch (ApprovalBatchException $e) {
            self::assertSame('approval_batch_already_executed', $e->errorCode);
        }

        // Dual-identity audit row for AiAgent call succeeds.
        $conn->insert(
            <<<'SQL'
            INSERT INTO sys_audit_log (id, actor_type, actor_kind, agent_client_id, delegating_user_id, action)
            VALUES (?::uuid, 'ai_agent', 'ai_agent', ?, ?::uuid, ?)
            SQL,
            [
                '01950000-0000-7000-8000-000000000050',
                'mcp-editor-bot',
                '01950000-0000-7000-8000-000000000777',
                'cms.draft.create',
            ],
        );

        // Chat-text confirmation MUST be rejected.
        $this->expectException(InvalidArgumentException::class);
        ElicitationUrlIssuer::assertAdminUiConfirmationOnly('chat_text');
    }
}
