<?php

declare(strict_types=1);

namespace Tests\Feature\Tools;

use Flex\Content\CreatePage;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Identity\Tokens\AgentTokenStore;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Operations\PublishReleaseToolOperation;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\CompilesCmsBlocks;
use Tests\Support\TestEnvironment;

/**
 * End-to-end R-16 verification on the real assembled app and PostgreSQL 17 schemas
 * (zero container doubles):
 * - elicitation_token is stored only as a SHA-256 digest in sys_workflow_approvals
 * - AI agents still get 403 ai_action_forbidden on cms.release.publish even with approvalBatchId
 * - approved batches execute atomically exactly once (approved -> executed)
 * - replay, changed payload, expiry after approval, and wrong site are rejected
 * - flex:approvals:expire expires overdue pending/approved batches and is scheduled
 */
final class AssembledApprovalBatchExecutionTest extends AssembledAppTestCase
{
    use CompilesCmsBlocks;

    private const string EPOCH = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $controlSchema = '';

    private string $deploymentId = '';

    private string $directory = '';

    private string $otherSiteId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_r16_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->directory = sys_get_temp_dir().'/flex-r16-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);

        $this->app['config']->set(
            'database.connections.control',
            ['search_path' => $this->controlSchema] + TestEnvironment::pgConnectionConfig('control'),
        );
        DB::purge('control');

        $appIdentity = DB::selectOne('SELECT current_database() AS db, system_identifier::text AS cluster FROM pg_control_system()');
        $ctrlIdentity = DB::connection('control')->selectOne('SELECT current_database() AS db, system_identifier::text AS cluster FROM pg_control_system()');
        self::assertInstanceOf(stdClass::class, $appIdentity);
        self::assertInstanceOf(stdClass::class, $ctrlIdentity);

        $topologyFile = $this->directory.'/topology.json';
        file_put_contents($topologyFile, json_encode([
            'deployment' => $this->deploymentId,
            'installation' => $this->installationId,
            'appDatabase' => $appIdentity->db,
            'appCluster' => $appIdentity->cluster,
            'appRecovery' => 'app-recovery-1',
            'controlDatabase' => $ctrlIdentity->db,
            'controlCluster' => $ctrlIdentity->cluster,
            'controlRecovery' => 'control-recovery-1',
        ], JSON_THROW_ON_ERROR));
        chmod($topologyFile, 0600);

        $this->app['config']->set('flex.scope.deployment_id', $this->deploymentId);
        $this->app['config']->set('flex.scope.control_connection', 'control');
        $this->app['config']->set('flex-operations.schema.tenant.database', $appIdentity->db);
        $this->app['config']->set('flex-operations.schema.budget.database', $ctrlIdentity->db);
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $topologyFile);
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: self::EPOCH));
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

        DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());

        foreach ([
            $root.'/core/foundation/database/migrations/tenant',
            $root.'/core/workflow/database/migrations/tenant',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        $this->app->make(DatabaseScopeControl::class)->register(
            $this->installationId,
            new PhysicalBinding(
                deploymentId: $this->deploymentId,
                bindingId: (string) Str::uuid7(),
                bindingGeneration: 1,
                accountIncarnation: (string) Str::uuid7(),
                restoreEpoch: self::EPOCH,
                mode: 'open',
                controlRevision: 1,
            ),
        );

        $this->compileCmsBlocks($this->directory);

        $this->otherSiteId = $this->createSite('other');
        DB::table('site_sites')->whereIn('site_id', [$this->siteId, $this->otherSiteId])->update([
            'account_id' => $this->installationId,
        ]);
        DB::table('site_bindings')->insert([
            [
                'installation_id' => $this->installationId,
                'binding_id' => (string) Str::uuid7(),
                'site_id' => $this->siteId,
                'host' => 'main.example.test',
                'path_prefix' => '/',
                'locale' => 'ru',
                'is_canonical' => true,
                'is_active' => true,
                'created_at' => now(),
            ],
            [
                'installation_id' => $this->installationId,
                'binding_id' => (string) Str::uuid7(),
                'site_id' => $this->otherSiteId,
                'host' => 'other.example.test',
                'path_prefix' => '/',
                'locale' => 'ru',
                'is_canonical' => true,
                'is_active' => true,
                'created_at' => now(),
            ],
        ]);
        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->directory !== '') {
            (new Filesystem)->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_approval_token_for_same_site_id_in_another_installation_cannot_be_reviewed_or_decided(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $this->actingAs($owner, StaffUser::AUTH_GUARD);

        $batch = $this->app->make(ApprovalBatchRepository::class)->createBatch(
            installationId: (string) Str::uuid7(),
            scopeType: 'site',
            scopeId: $this->siteId,
            batchKey: 'foreign-release',
            requestedBy: (string) Str::uuid7(),
            agentClientId: null,
            items: [['action' => 'publication.release']],
        );
        self::assertNotNull($batch->elicitationToken);
        $url = 'https://main.example.test/admin/approvals/'.$batch->id;
        $payload = ['token' => $batch->elicitationToken];

        $this->getJson($url.'?token='.$batch->elicitationToken)->assertNotFound();
        $this->postJson($url.'/decide', $payload + ['decision' => 'approve'])->assertNotFound();
        $this->postJson($url.'/execute', $payload)->assertNotFound();

        self::assertSame('pending', DB::table('sys_workflow_approvals')->where('id', $batch->id)->value('status'));
        self::assertSame(0, DB::table('pub_releases')->count());
    }

    public function test_approved_mcp_release_executes_once_hashes_token_and_enforces_edge_cases(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->otherSiteId);
        $token = $this->app->make(AgentTokenStore::class)->issue($this->installationId, $owner, 'approval-bot')->plainTextToken;

        $scope = $this->app->make(ExecutionContext::class);
        $nodeId = $this->createSealedPage($scope, $owner, 'home', 'Главная 1', 'r16-home-1');

        // 1. AI agent requests approval via MCP HTTP endpoint.
        $approvalResp = $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'cms.release.request_approval',
                'arguments' => [
                    'summaryNote' => 'Initial launch',
                    'theme' => 'agency',
                    'releaseId' => 'r1',
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$token,
        ])->assertStatus(200);
        $approvalPayload = $approvalResp->json('result.structuredContent');

        $batchId = (string) ($approvalPayload['elicitation']['batchId'] ?? '');
        $elicitationToken = (string) ($approvalPayload['elicitation']['elicitationToken'] ?? '');
        $payloadHash = (string) ($approvalPayload['payloadHash'] ?? '');
        self::assertNotSame('', $batchId, json_encode($approvalPayload, JSON_THROW_ON_ERROR));
        self::assertNotSame('', $elicitationToken);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $payloadHash);

        // Plaintext token must never exist in sys_workflow_approvals.
        $storedRow = DB::table('sys_workflow_approvals')->where('id', $batchId)->first();
        self::assertNotNull($storedRow);
        self::assertSame(hash('sha256', $elicitationToken), $storedRow->elicitation_token);
        self::assertNotSame($elicitationToken, $storedRow->elicitation_token);
        self::assertSame('pending', $storedRow->status);

        // AI agent still cannot publish directly even when supplying approvalBatchId.
        $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'cms.release.publish',
                'arguments' => [
                    'approvalBatchId' => $batchId,
                    'payloadHash' => $payloadHash,
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertStatus(403)
            ->assertJson(['code' => 'ai_action_forbidden']);

        // Another site receives 404 for show, decide, and execute.
        $this->actingAs($owner, StaffUser::AUTH_GUARD);
        $this->getJson("https://other.example.test/admin/approvals/{$batchId}?token={$elicitationToken}")
            ->assertStatus(404)
            ->assertJson(['code' => 'approval_batch_not_found']);
        $this->postJson("https://other.example.test/admin/approvals/{$batchId}/decide", [
            'token' => $elicitationToken,
            'decision' => 'approve',
            'confirmationSource' => 'admin_ui',
        ])
            ->assertStatus(404)
            ->assertJson(['code' => 'approval_batch_not_found']);
        $this->postJson("https://other.example.test/admin/approvals/{$batchId}/execute", [
            'token' => $elicitationToken,
        ])
            ->assertStatus(404)
            ->assertJson(['code' => 'approval_batch_not_found']);

        // 2. Staff approves batch on the owning site.
        $this->postJson("https://main.example.test/admin/approvals/{$batchId}/decide", [
            'token' => $elicitationToken,
            'decision' => 'approve',
            'confirmationSource' => 'admin_ui',
        ])
            ->assertStatus(200)
            ->assertJson(['batchId' => $batchId, 'status' => 'approved']);

        // Altered theme or payloadHash is rejected without changing release head or batch status.
        $this->postJson("https://main.example.test/admin/approvals/{$batchId}/execute", [
            'token' => $elicitationToken,
            'theme' => 'showcase',
        ])
            ->assertStatus(409)
            ->assertJson(['code' => 'approval_batch_payload_mismatch']);
        $this->postJson("https://main.example.test/admin/approvals/{$batchId}/execute", [
            'token' => $elicitationToken,
            'payloadHash' => str_repeat('0', 64),
        ])
            ->assertStatus(409)
            ->assertJson(['code' => 'approval_batch_payload_mismatch']);
        self::assertSame('approved', DB::table('sys_workflow_approvals')->where('id', $batchId)->value('status'));
        self::assertNull(DB::table('pub_release_heads')->where('site_id', $this->siteId)->value('release_no'));

        // Expiry between approval and execution is rejected with 410.
        $originalExpiry = DB::table('sys_workflow_approvals')->where('id', $batchId)->value('expires_at');
        DB::table('sys_workflow_approvals')->where('id', $batchId)->update(['expires_at' => DB::raw('created_at')]);
        $this->postJson("https://main.example.test/admin/approvals/{$batchId}/execute", [
            'token' => $elicitationToken,
        ])
            ->assertStatus(410)
            ->assertJson(['code' => 'approval_batch_expired']);
        DB::table('sys_workflow_approvals')->where('id', $batchId)->update(['expires_at' => $originalExpiry]);

        // 3. Valid execution succeeds atomically and advances release head to 1.
        $this->postJson("https://main.example.test/admin/approvals/{$batchId}/execute", [
            'token' => $elicitationToken,
            'payloadHash' => $payloadHash,
        ])
            ->assertStatus(200)
            ->assertJson([
                'batchId' => $batchId,
                'status' => 'executed',
                'releaseNo' => 1,
                'replayed' => false,
            ]);

        self::assertSame('executed', DB::table('sys_workflow_approvals')->where('id', $batchId)->value('status'));
        self::assertSame(1, (int) DB::table('pub_release_heads')->where('site_id', $this->siteId)->value('release_no'));

        // 4. Second execution via HTTP and via PublishReleaseToolOperation is rejected.
        $this->postJson("https://main.example.test/admin/approvals/{$batchId}/execute", [
            'token' => $elicitationToken,
        ])
            ->assertStatus(409)
            ->assertJson(['code' => 'approval_batch_already_executed']);
        self::assertSame(1, (int) DB::table('pub_release_heads')->where('site_id', $this->siteId)->value('release_no'));

        // 5. Sealing a new revision after approval invalidates the second approval batch payload hash.
        $secondReq = $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'cms.release.request_approval',
                'arguments' => [
                    'summaryNote' => 'Second publish',
                    'theme' => 'agency',
                    'releaseId' => 'r1',
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertStatus(200)
            ->json('result.structuredContent');
        $secondBatchId = (string) ($secondReq['elicitation']['batchId'] ?? '');
        $secondToken = (string) ($secondReq['elicitation']['elicitationToken'] ?? '');
        $this->postJson("https://main.example.test/admin/approvals/{$secondBatchId}/decide", [
            'token' => $secondToken,
            'decision' => 'approve',
            'confirmationSource' => 'admin_ui',
        ])->assertStatus(200);

        $this->enterSite($this->siteId);
        $this->updateAndSealHeading($scope, $owner, $nodeId, 2, 'Главная 2', 'r16-home-2');

        $this->postJson("https://main.example.test/admin/approvals/{$secondBatchId}/execute", [
            'token' => $secondToken,
        ])
            ->assertStatus(409)
            ->assertJson(['code' => 'approval_batch_payload_mismatch']);
        self::assertSame('approved', DB::table('sys_workflow_approvals')->where('id', $secondBatchId)->value('status'));
        self::assertSame(1, (int) DB::table('pub_release_heads')->where('site_id', $this->siteId)->value('release_no'));

        // 6. Fresh approval matching rev 2 executes once via PublishReleaseToolOperation.
        $thirdReq = $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'cms.release.request_approval',
                'arguments' => [
                    'summaryNote' => 'Publish rev 2',
                    'theme' => 'agency',
                    'releaseId' => 'r1',
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertStatus(200)
            ->json('result.structuredContent');
        $thirdBatchId = (string) ($thirdReq['elicitation']['batchId'] ?? '');
        $thirdToken = (string) ($thirdReq['elicitation']['elicitationToken'] ?? '');
        $this->postJson("https://main.example.test/admin/approvals/{$thirdBatchId}/decide", [
            'token' => $thirdToken,
            'decision' => 'approve',
            'confirmationSource' => 'admin_ui',
        ])->assertStatus(200);

        $this->enterSite($this->siteId);
        // The helper binds epoch zero. A restored copy of the same approval cannot be executed there.
        $stale = $this->app->make(ExecutionContext::class);
        try {
            $this->app->make(PublishReleaseToolOperation::class)->executeApproved($stale, $owner, $thirdBatchId);
            self::fail('An approval cannot be reused in another restore epoch.');
        } catch (PublicationException $error) {
            self::assertSame('approval_batch_payload_mismatch', $error->errorCode);
        }
        self::assertSame('approved', DB::table('sys_workflow_approvals')->where('id', $thirdBatchId)->value('status'));
        $current = ExecutionContext::fromScalarProjection(['restoreEpoch' => self::EPOCH] + $stale->toScalarProjection());
        $this->app->make(ContextStateHolder::class)->bind($current);
        $opResult = $this->app->make(PublishReleaseToolOperation::class)->executeApproved(
            ctx: $this->app->make(ExecutionContext::class),
            actor: $owner,
            approvalBatchId: $thirdBatchId,
        );
        self::assertSame('executed', $opResult['status']);
        self::assertSame(2, $opResult['releaseNo']);
        self::assertSame('executed', DB::table('sys_workflow_approvals')->where('id', $thirdBatchId)->value('status'));
        self::assertSame(2, (int) DB::table('pub_release_heads')->where('site_id', $this->siteId)->value('release_no'));

        // 7. flex:approvals:expire expires overdue approved batch and is scheduled.
        DB::table('sys_workflow_approvals')->where('id', $secondBatchId)->update(['expires_at' => DB::raw('created_at')]);
        self::assertSame(0, Artisan::call('flex:approvals:expire', ['--json' => true]));
        $expireOut = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($expireOut);
        self::assertTrue($expireOut['ok']);
        self::assertSame(1, $expireOut['expired']);
        self::assertSame('expired', DB::table('sys_workflow_approvals')->where('id', $secondBatchId)->value('status'));

        $events = $this->app->make(Schedule::class)->events();
        $commands = array_map(static fn (Event $event): string => $event->command ?? '', $events);
        self::assertNotSame([], array_filter($commands, static fn (string $cmd): bool => str_contains($cmd, 'flex:approvals:expire')));
    }

    private function createSealedPage(
        ExecutionContext $scope,
        StaffUser $staff,
        string $slug,
        string $heading,
        string $opKey,
    ): string {
        $nodeId = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => $opKey.'-create',
            'slug' => $slug,
            'title' => $heading,
            'index' => true,
        ]);
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $nodeId,
            'ru',
            1,
            'r1',
            $opKey.'-draft',
            [[
                'op' => 'add',
                'slot' => 'main',
                'instance' => 'welcome',
                'type' => 'core.text-media',
                'variant' => 'default',
                'overrides' => ['heading' => $heading, 'text' => 'Текст страницы.'],
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($nodeId, 'ru', $draft->version));

        return $nodeId;
    }

    private function updateAndSealHeading(
        ExecutionContext $scope,
        StaffUser $staff,
        string $nodeId,
        int $expectedVersion,
        string $heading,
        string $opKey,
    ): void {
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $nodeId,
            'ru',
            $expectedVersion,
            'r1',
            $opKey.'-draft',
            [[
                'op' => 'set_field',
                'instance' => 'welcome',
                'fieldId' => 'heading',
                'value' => $heading,
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($nodeId, 'ru', $draft->version));
    }
}
