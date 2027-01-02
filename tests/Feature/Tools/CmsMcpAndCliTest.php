<?php

declare(strict_types=1);

namespace Tests\Feature\Tools;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Principal as AccessPrincipal;
use Flex\AdminKit\Components\MediaPickerField;
use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\Field;
use Flex\Content\Blueprints\TypeDefinition;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Enums\ContentKind;
use Flex\Dam\Contracts\AssetManager;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Operations\Audit\OperationAuditLogger;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Http\ApprovalBatchController;
use Flex\Publication\Mcp\CmsMcpServerFactory;
use Flex\Tools\Mcp\Laravel\ElicitationUrlIssuer;
use Flex\Workflow\Approvals\ApprovalBatchException;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Factory as ViewFactory;
use Packman\Schema\Laravel\PackmanMigration;
use RuntimeException;
use Tenant\Enums\IsolationMode;
use Tests\Support\CompilesCmsBlocks;
use Tests\Support\TestEnvironment;

/**
 * End-to-end integration test for FlexCMS MCP 2025-11-25 server (tools, resources, prompts,
 * AiAgentPolicyGuard 403 enforcement, URL-mode Elicitation ApprovalBatch on PG 17, dual-identity audit),
 * fail-closed MediaPickerField validation, and AI-friendly Artisan CLI commands.
 */
final class CmsMcpAndCliTest extends TestCase
{
    use CompilesCmsBlocks;

    private ?Connection $connection = null;

    private string $schemaName = '';

    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->schemaName = 'cms_mcp_'.bin2hex(random_bytes(4));
        $this->tmpDir = sys_get_temp_dir().'/flexcms-mcp-cli-'.bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0700, true);

        $app = $this->app;

        $pgConfig = TestEnvironment::pgConnectionConfig('app');
        $app->make('config')->set('database.default', 'pgsql');
        $app->make('config')->set('database.connections.pgsql', $pgConfig);
        $app->make('db')->purge('pgsql');

        /** @var Connection $conn */
        $conn = $app->make('db')->connection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}, public");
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

        $siteMigration = require dirname(__DIR__, 3).'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php';
        if ($siteMigration instanceof PackmanMigration && method_exists($siteMigration, 'up')) {
            $siteMigration->up();
        }

        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->connection instanceof Connection && $this->schemaName !== '') {
                $this->connection->statement('SET search_path TO public');
                $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
                $this->connection->disconnect();
            }
            if ($this->tmpDir !== '') {
                new Filesystem()->deleteDirectory($this->tmpDir);
            }
        } finally {
            // Laravel clears the process-wide queue payload callbacks installed by the application.
            parent::tearDown();
        }
    }

    public function test_mcp_server_full_jsonrpc_lifecycle_ai_policy_guard_and_url_elicitation_approval(): void
    {
        $app = $this->app;
        $conn = $this->connection ?? throw new RuntimeException('DB not connected.');

        $installationId = (string) Str::uuid7();
        $tenantId = (string) Str::uuid7();
        $siteId = (string) Str::uuid7();
        $staffId = (string) Str::uuid7();

        $ctx = new ExecutionContext(
            installationId: $installationId,
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', $siteId),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $app->make(ContextStateHolder::class)->bind($ctx);
        $conn->table('site_sites')->insert([
            'installation_id' => $installationId,
            'site_id' => $siteId,
            'account_id' => $tenantId,
            'handle' => 'mcp-site',
            'title' => 'MCP Site',
            'default_locale' => 'en',
            'enabled_locales' => '["en"]',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conn->table('site_bindings')->insert([
            'installation_id' => $installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $siteId,
            'host' => 'mcp.example.test',
            'path_prefix' => '/',
            'locale' => 'en',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => now(),
        ]);
        $app->instance(OperationAuditLogger::class, new OperationAuditLogger(static fn (): Connection => $conn));
        $app->instance(AccessChecker::class, new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        });
        $app->instance(ElicitationUrlIssuer::class, new ElicitationUrlIssuer($conn));
        $app->instance(ApprovalBatchRepository::class, new ApprovalBatchRepository($conn));

        $releaseStub = self::createStub(ReleaseRepository::class);
        $releaseStub->method('head')->willReturn(new ReleaseRef($installationId, $siteId, null));
        $releaseStub->method('load')->willReturn(null);
        $releaseStub->method('listRoutesForRelease')->willReturn([]);
        $app->instance(ReleaseRepository::class, $releaseStub);

        $docStub = self::createStub(DocumentRepository::class);
        $docStub->method('latestPageRevisions')->willReturn([]);
        $app->instance(DocumentRepository::class, $docStub);

        $app->make(BlueprintRegistry::class)->register(new TypeDefinition(
            typeKey: 'studio.news',
            package: 'studio/content-types',
            tablePrefix: 'ct',
            primaryTable: 'ct_news',
            schemaVersion: 1,
            fields: [Field::text('studio.news.headline', 'headline', max: 160)->label('Headline')->requiredOnCreate()->notNull()],
            tables: ['ct_news'],
            contentKind: ContentKind::Collection,
            routePattern: '/news/{slug}',
            label: 'News',
        ));

        $server = $app->make(CmsMcpServerFactory::class)->build($conn);

        // 1. Initialize & protocol version
        $init = $server->dispatchJson(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], JSON_THROW_ON_ERROR));
        self::assertSame(200, $init['httpStatus']);
        self::assertSame('2025-11-25', $init['body']['result']['protocolVersion'] ?? null);

        // 2. Resources list & read blueprints
        $resList = $server->dispatchJson(json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list', 'params' => []], JSON_THROW_ON_ERROR));
        $uris = array_column($resList['body']['result']['resources'] ?? [], 'uri');
        self::assertContains('flexcms://schema/blueprints', $uris);
        self::assertContains('flexcms://schema/blocks', $uris);

        $bpRead = $server->dispatchJson(json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'resources/read',
            'params' => ['uri' => 'flexcms://schema/blueprints'],
        ], JSON_THROW_ON_ERROR));
        $bpText = (string) ($bpRead['body']['result']['contents'][0]['text'] ?? '');
        self::assertStringContainsString('studio.news', $bpText);

        // 3. Prompts list & get
        $promptGet = $server->dispatchJson(json_encode([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'prompts/get',
            'params' => ['name' => 'create-landing-page', 'arguments' => ['topic' => 'Spring Sale', 'locale' => 'en']],
        ], JSON_THROW_ON_ERROR));
        $promptText = (string) ($promptGet['body']['result']['messages'][0]['content']['text'] ?? '');
        self::assertStringContainsString('Spring Sale', $promptText);

        // 4. Read tool succeeds for AI agent AND records dual-identity audit log
        $listCall = $server->dispatchJson(
            rawJson: json_encode([
                'jsonrpc' => '2.0',
                'id' => 5,
                'method' => 'tools/call',
                'params' => ['name' => 'cms.blueprint.list', 'arguments' => ['includeJsonSchema' => true]],
            ], JSON_THROW_ON_ERROR),
            principalKind: PrincipalKind::AiAgent,
            principalId: $staffId,
            agentClientId: 'claude-code-test',
        );
        self::assertSame(200, $listCall['httpStatus']);
        self::assertFalse((bool) ($listCall['body']['result']['isError'] ?? true), json_encode($listCall['body'] ?? $listCall, JSON_THROW_ON_ERROR));

        $auditCount = $conn->table('sys_audit_log')
            ->where('actor_kind', 'ai_agent')
            ->where('agent_client_id', 'claude-code-test')
            ->where('delegating_user_id', $staffId)
            ->where('action', 'operation.cms.blueprint.list')
            ->count();
        self::assertSame(1, $auditCount);

        // 5. Direct publish is STRICTLY BLOCKED for AI agents with RFC 9457 403 ai_action_forbidden
        $publishBlocked = $server->dispatchJson(
            rawJson: json_encode([
                'jsonrpc' => '2.0',
                'id' => 6,
                'method' => 'tools/call',
                'params' => ['name' => 'cms.release.publish', 'arguments' => []],
            ], JSON_THROW_ON_ERROR),
            principalKind: PrincipalKind::AiAgent,
            principalId: $staffId,
            agentClientId: 'claude-code-test',
        );
        self::assertSame(403, $publishBlocked['httpStatus']);
        self::assertSame('application/problem+json', $publishBlocked['headers']['Content-Type'] ?? null);
        self::assertSame('ai_action_forbidden', $publishBlocked['body']['code'] ?? null);

        // The approval names the block release that staff will publish.
        $this->compileCmsBlocks($this->tmpDir);
        // 6. AI agent requests URL-mode Elicitation approval -> persists pending ApprovalBatch in PG 17
        $approvalReq = $server->dispatchJson(
            rawJson: json_encode([
                'jsonrpc' => '2.0',
                'id' => 7,
                'method' => 'tools/call',
                'params' => ['name' => 'cms.release.request_approval', 'arguments' => ['summaryNote' => 'Ready for QA']],
            ], JSON_THROW_ON_ERROR),
            principalKind: PrincipalKind::AiAgent,
            principalId: $staffId,
            agentClientId: 'claude-code-test',
        );
        self::assertSame(200, $approvalReq['httpStatus'], json_encode($approvalReq['body'] ?? $approvalReq, JSON_THROW_ON_ERROR));
        $elicitation = $approvalReq['body']['result']['structuredContent']['elicitation'] ?? [];
        self::assertIsArray($elicitation);
        self::assertSame('url', $elicitation['mode'] ?? null, json_encode($approvalReq['body'] ?? $approvalReq, JSON_THROW_ON_ERROR));
        $batchId = (string) ($elicitation['batchId'] ?? '');
        $token = (string) ($elicitation['elicitationToken'] ?? '');
        $payloadHash = (string) ($elicitation['payloadHash'] ?? '');
        self::assertNotSame('', $batchId);

        // tools/list must omit empty "properties" instead of emitting JSON array [],
        // and expose optional idempotencyKey on idempotent tools.
        $toolsList = $server->dispatchJson(json_encode(['jsonrpc' => '2.0', 'id' => 71, 'method' => 'tools/list', 'params' => []], JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('"properties":[]', json_encode($toolsList['body'] ?? [], JSON_THROW_ON_ERROR));
        $toolsByName = array_column($toolsList['body']['result']['tools'] ?? [], null, 'name');
        self::assertArrayHasKey('idempotencyKey', $toolsByName['cms.release.request_approval']['inputSchema']['properties'] ?? []);
        self::assertNotSame('', $token);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $payloadHash);

        // Plaintext token MUST NEVER be persisted in sys_workflow_approvals.
        $storedToken = $conn->table('sys_workflow_approvals')->where('id', $batchId)->value('elicitation_token');
        self::assertSame(hash('sha256', $token), $storedToken);
        self::assertNotSame($token, $storedToken);

        // 7. ApprovalBatchController rejects chat_text confirmation (403) and accepts admin_ui human staff approval (200)
        $staffPrincipal = AccessPrincipal::staff($staffId, $tenantId);
        $guard = self::createStub(Guard::class);
        $guard->method('user')->willReturn($staffPrincipal);
        $auth = self::createStub(AuthFactory::class);
        $auth->method('guard')->willReturn($guard);
        $access = self::createStub(AccessChecker::class);
        $access->method('allowed')->willReturnOnConsecutiveCalls(false, true, true);
        $controller = new ApprovalBatchController(new ApprovalBatchRepository($conn), $access, $auth);
        $inSite = static function (Request $request, string $site) use ($ctx, $tenantId): Request {
            $request->attributes->set(ExecutionContext::class, new ExecutionContext(
                $ctx->installationId, $tenantId, IsolationMode::Single, new ScopeDimension($tenantId, 'site', $site),
                $ctx->locale, 'web', $ctx->restoreEpoch, $ctx->appId,
            ));

            return $request;
        };
        $approve = static fn (string $site): Request => $inSite(Request::create("/admin/approvals/{$batchId}/decide", 'POST', [
            'token' => $token,
            'decision' => 'approve',
            'confirmationSource' => 'admin_ui',
        ]), $site);
        self::assertSame(404, $controller->decide($approve((string) Str::uuid7()), $batchId)->getStatusCode(), 'batch of another site');
        self::assertSame(403, $controller->decide($approve($siteId), $batchId)->getStatusCode(), 'staff without publish permission');
        $chatReject = $controller->decide(
            Request::create("/admin/approvals/{$batchId}/decide", 'POST', [
                'token' => $token,
                'decision' => 'approve',
                'confirmationSource' => 'chat_text',
            ]),
            $batchId,
        );
        self::assertSame(403, $chatReject->getStatusCode());

        $expiresAt = $conn->table('sys_workflow_approvals')->where('id', $batchId)->value('expires_at');
        $conn->table('sys_workflow_approvals')->where('id', $batchId)->update(['expires_at' => $conn->raw('created_at')]);
        self::assertSame(410, $controller->decide($approve($siteId), $batchId)->getStatusCode(), 'expired batch');
        $conn->table('sys_workflow_approvals')->where('id', $batchId)->update(['expires_at' => $expiresAt]);

        $staffApprove = $controller->decide($approve($siteId), $batchId);
        self::assertSame(200, $staffApprove->getStatusCode());
        $approvedRow = $conn->table('sys_workflow_approvals')->where('id', $batchId)->first();
        self::assertNotNull($approvedRow);
        self::assertSame('approved', $approvedRow->status);
        self::assertSame($staffId, $approvedRow->decided_by);

        $repo = new ApprovalBatchRepository($conn);
        $lookedUp = $repo->findByToken($token);
        self::assertNotNull($lookedUp);
        self::assertNull($lookedUp->elicitationToken);

        // Changed payload hash is refused.
        try {
            $repo->consume($batchId, str_repeat('0', 64), $installationId, 'site', $siteId);
            self::fail('Expected mismatched payloadHash to fail.');
        } catch (ApprovalBatchException $e) {
            self::assertSame('approval_batch_payload_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Another site is refused with 404.
        try {
            $repo->consume($batchId, $payloadHash, $installationId, 'site', (string) Str::uuid7());
            self::fail('Expected wrong site to fail.');
        } catch (ApprovalBatchException $e) {
            self::assertSame('approval_batch_not_found', $e->errorCode);
            self::assertSame(404, $e->httpStatus);
        }

        // Expiry between approval and execution is refused with 410.
        $conn->table('sys_workflow_approvals')->where('id', $batchId)->update(['expires_at' => $conn->raw('created_at')]);
        try {
            $repo->consume($batchId, $payloadHash, $installationId, 'site', $siteId);
            self::fail('Expected expired approved batch to fail.');
        } catch (ApprovalBatchException $e) {
            self::assertSame('approval_batch_expired', $e->errorCode);
            self::assertSame(410, $e->httpStatus);
        }
        $conn->table('sys_workflow_approvals')->where('id', $batchId)->update(['expires_at' => $expiresAt]);

        // Valid consumption moves approved -> executed exactly once.
        $consumed = $repo->consume($batchId, $payloadHash, $installationId, 'site', $siteId);
        self::assertSame('executed', $consumed->status);
        self::assertSame('executed', $conn->table('sys_workflow_approvals')->where('id', $batchId)->value('status'));

        // Second consumption is refused with 409.
        try {
            $repo->consume($batchId, $payloadHash, $installationId, 'site', $siteId);
            self::fail('Expected second consumption to fail.');
        } catch (ApprovalBatchException $e) {
            self::assertSame('approval_batch_already_executed', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // expirePending() expires overdue pending/approved batches.
        $overdue = $repo->createBatch(
            installationId: $installationId,
            scopeType: 'site',
            scopeId: $siteId,
            batchKey: 'overdue-batch-1',
            requestedBy: $staffId,
            agentClientId: 'claude-code-test',
            items: [['action' => 'test']],
            ttlSeconds: 1,
        );
        self::assertSame(1, $repo->expirePending($overdue->expiresAt));
        self::assertSame('expired', $conn->table('sys_workflow_approvals')->where('id', $overdue->id)->value('status'));

        // 8. MediaPickerField fails closed when asset cannot be verified via AssetManager
        $assetStub = self::createStub(AssetManager::class);
        $assetStub->method('find')->willReturn(null);
        $app->instance(AssetManager::class, $assetStub);

        $field = MediaPickerField::make('hero_image')
            ->forSite($siteId)
            ->targetVisibility('public');
        try {
            $field->validateAndDehydrate((string) Str::uuid7());
            self::fail('Expected MediaPickerField to fail closed on unverified file ID.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('hero_image', $e->errors());
        }
    }

    public function test_ai_developer_cli_commands_emit_valid_json_and_scaffold_compilable_code(): void
    {
        $app = $this->app;
        $kernel = $app->make(ConsoleKernel::class);

        // flex:introspect --json
        self::assertSame(0, $kernel->call('flex:introspect', ['--json' => true]));
        $introspect = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($introspect);
        self::assertSame('2025-11-25', $introspect['mcpProtocolVersion']);
        self::assertSame(12, $introspect['counts']['mcpTools']);
        self::assertGreaterThanOrEqual(19, $introspect['counts']['blocks']);

        // flex:theme:audit --json
        self::assertSame(0, $kernel->call('flex:theme:audit', ['--json' => true]));
        $audit = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($audit);
        self::assertTrue($audit['ok']);
        self::assertTrue($audit['passed']);

        // flex:make:blueprint + flex:content:types
        $bpDir = $this->tmpDir.'/content-types';
        $genDir = $this->tmpDir.'/generated';
        $schemaDir = $this->tmpDir.'/schemas';

        self::assertSame(0, $kernel->call('flex:make:blueprint', [
            'name' => 'product-review',
            '--kind' => 'collection',
            '--path' => $bpDir,
            '--json' => true,
        ]));
        $bpOut = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($bpOut);
        self::assertTrue($bpOut['ok']);
        self::assertFileExists($bpDir.'/product-review.php');

        self::assertSame(0, $kernel->call('flex:content:types', [
            '--source' => $bpDir,
            '--output' => $genDir,
            '--schema-dir' => $schemaDir,
            '--json' => true,
        ]));
        $genOut = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($genOut);
        self::assertTrue($genOut['ok']);
        self::assertGreaterThanOrEqual(1, $genOut['count']);
        self::assertFileExists($genDir.'/StudioProductReviewData.php');
        self::assertFileExists($schemaDir.'/studio.product_review.schema.json');

        // flex:make:block -> must pass flex:theme:audit!
        $blocksDir = $this->tmpDir.'/blocks';
        self::assertSame(1, $kernel->call('flex:make:block', [
            'name' => 'feature-grid',
            '--prefix' => 'site_news',
            '--path' => $blocksDir,
            '--json' => true,
        ]));
        self::assertStringContainsString('invalid_block_key:site_news.feature-grid', $kernel->output());
        self::assertDirectoryDoesNotExist($blocksDir);

        self::assertSame(0, $kernel->call('flex:make:block', [
            'name' => 'feature-grid',
            '--slot' => 'main',
            '--path' => $blocksDir,
            '--json' => true,
        ]));
        $blockOut = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($blockOut);
        self::assertSame('studio.feature-grid', $blockOut['key']);
        self::assertFileExists($blocksDir.'/FeatureGrid/Definition.php');
        $template = $blocksDir.'/FeatureGrid/views/default.blade.php';
        $views = $app->make(ViewFactory::class);
        $html = $views->file($template, ['view' => (object) ['heading' => '<x>', 'body' => '0']])->render();
        self::assertStringContainsString('>&lt;x&gt;</h2>', $html);
        self::assertStringContainsString('>0</p>', $html);
        $withoutBody = $views->file($template, ['view' => (object) ['heading' => 'Title']])->render();
        self::assertStringNotContainsString('<p ', $withoutBody);

        self::assertSame(0, $kernel->call('flex:theme:audit', ['--path' => [$this->tmpDir], '--strict' => true, '--json' => true]));
        $scaffoldAudit = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($scaffoldAudit);
        self::assertTrue($scaffoldAudit['passed']);
    }
}
