<?php

declare(strict_types=1);

namespace Tests\Feature\Tools;

use DateTimeImmutable;
use Flex\Content\CreatePage;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Identity\Tokens\AgentTokenStore;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Release\BlockReleases;
use Flex\Render\RenderServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;

/**
 * End-to-end R-14 verification of stateless bearer-token authentication on POST /mcp/v1
 * against the real assembled app and PostgreSQL 17 (zero container doubles).
 */
final class AssembledMcpHttpAuthTest extends AssembledAppTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        foreach ([
            $root.'/core/foundation/database/migrations/tenant',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        $this->directory = sys_get_temp_dir().'/flex-mcp-auth-'.bin2hex(random_bytes(6));
        $this->app['config']->set('flex-render.themes_path', $root.'/themes');
        $this->app['config']->set('flex-render.themes', ['agency', 'showcase']);
        $this->app['config']->set('flex-render.themeply.path', $root.'/extra/vendors/themeply/packages/css');
        $this->app['config']->set('flex-render.themeply.sha256', 'df5408f98f9458ff32f3aa7744876b642c17b33909ac2272d6ed7d38401af3de');
        $this->app['config']->set('flex-render.themeply.commit', 'cd643b9987e0d7e1d6b18907e7c7459954d9b4b6');
        $this->app['config']->set('flex-render.themeply.lock', 'bfd0f6a0db77cbfaeb644577e2ef2f71b5349f93c3d43e5b12cbbb82c0cda73a');
        $this->app->instance(BlockReleases::class, new BlockReleases($this->directory.'/releases', $this->directory.'/views', $this->directory.'/assets', basePath: $root));
        self::assertSame(0, Artisan::call('flex:blocks:compile', ['release' => 'r1']), Artisan::output());
        (new RenderServiceProvider($this->app))->register();
        $this->app->make(BlockRegistry::class);

        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId));
        DB::table('site_sites')->where('site_id', $this->siteId)->update([
            'account_id' => $this->installationId,
        ]);
        DB::table('site_bindings')->insert([
            'installation_id' => $this->installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $this->siteId,
            'host' => 'main.example.test',
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => now(),
        ]);
        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_unauthenticated_and_staff_session_requests_are_rejected_with_401(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);

        $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];

        $this->postJson('https://main.example.test/mcp/v1', $payload)
            ->assertStatus(401)
            ->assertJson(['code' => 'authentication_required']);

        // Staff session without bearer token must NOT be accepted.
        $this->actingAs($owner, StaffUser::AUTH_GUARD)
            ->postJson('https://main.example.test/mcp/v1', $payload)
            ->assertStatus(401)
            ->assertJson(['code' => 'authentication_required']);
    }

    public function test_valid_bearer_token_lists_tools_ignores_spoofed_header_and_enforces_ai_policy(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $tokens = $this->app->make(AgentTokenStore::class);
        $issued = $tokens->issue($this->installationId, $owner, 'trusted-mcp-bot', 'Trusted Bot');

        // Confirm only SHA-256 digest is stored in idn_agent_tokens.
        $row = DB::table('idn_agent_tokens')->where('id', $issued->token->id)->first();
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $issued->plainTextToken), $row->token_hash);
        self::assertNotSame($issued->plainTextToken, $row->token_hash);

        $list = $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => [],
        ], [
            'Authorization' => 'Bearer '.$issued->plainTextToken,
        ])
            ->assertStatus(200)
            ->json('result.tools');

        self::assertIsArray($list);
        self::assertNotEmpty($list);

        // Spoofed X-Agent-Client-Id header must be completely ignored in favor of token's agent_client_id.
        $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'cms.page.list', 'arguments' => []],
        ], [
            'Authorization' => 'Bearer '.$issued->plainTextToken,
            'X-Agent-Client-Id' => 'spoofed-header-agent',
        ])->assertStatus(200);

        $allowedAudit = DB::table('sys_audit_log')
            ->where('action', 'operation.cms.page.list')
            ->whereRaw("context->>'outcome' = 'allowed'")
            ->first();
        self::assertNotNull($allowedAudit);
        self::assertSame('ai_agent', $allowedAudit->actor_kind);
        self::assertSame('trusted-mcp-bot', $allowedAudit->agent_client_id);
        self::assertSame($owner->id, $allowedAudit->delegating_user_id);

        // AiAgentPolicyGuard blocks publish unconditionally and records token agent_client_id.
        $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'cms.release.publish', 'arguments' => ['theme' => 'agency']],
        ], [
            'Authorization' => 'Bearer '.$issued->plainTextToken,
            'X-Agent-Client-Id' => 'spoofed-header-agent',
        ])
            ->assertStatus(403)
            ->assertJson(['code' => 'ai_action_forbidden']);

        $publishAudit = DB::table('sys_audit_log')
            ->where('action', 'operation.cms.release.publish')
            ->first();
        self::assertNotNull($publishAudit);
        self::assertSame('ai_agent', $publishAudit->actor_kind);
        self::assertSame('trusted-mcp-bot', $publishAudit->agent_client_id);
        self::assertSame($owner->id, $publishAudit->delegating_user_id);
    }

    public function test_revoked_expired_wrong_installation_and_deactivated_staff_tokens_return_401(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $tokens = $this->app->make(AgentTokenStore::class);

        $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];

        // 1. Revoked token.
        $revoked = $tokens->issue($this->installationId, $owner, 'revoked-bot');
        self::assertTrue($tokens->revoke($this->installationId, $revoked->token->id));
        $this->postJson('https://main.example.test/mcp/v1', $payload, [
            'Authorization' => 'Bearer '.$revoked->plainTextToken,
        ])->assertStatus(401);

        // 2. Expired token.
        $expired = $tokens->issue($this->installationId, $owner, 'expired-bot', expiresAt: new DateTimeImmutable('-5 minutes'));
        $this->postJson('https://main.example.test/mcp/v1', $payload, [
            'Authorization' => 'Bearer '.$expired->plainTextToken,
        ])->assertStatus(401);

        // 3. Wrong installation.
        $otherInstallation = (string) Str::uuid7();
        $otherStaff = StaffUser::query()->create([
            'id' => (string) Str::uuid7(),
            'installation_id' => $otherInstallation,
            'email' => 'other-inst@example.test',
            'name' => 'Other Inst Staff',
            'is_active' => true,
        ]);
        $foreignToken = $tokens->issue($otherInstallation, $otherStaff, 'foreign-bot');
        $this->postJson('https://main.example.test/mcp/v1', $payload, [
            'Authorization' => 'Bearer '.$foreignToken->plainTextToken,
        ])->assertStatus(401);

        // 4. Active token whose delegating staff user is deactivated.
        $active = $tokens->issue($this->installationId, $owner, 'active-bot');
        $owner->forceFill(['is_active' => false])->save();
        $this->postJson('https://main.example.test/mcp/v1', $payload, [
            'Authorization' => 'Bearer '.$active->plainTextToken,
        ])->assertStatus(401);
    }

    public function test_token_abilities_restrict_mcp_operations(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);

        $this->enterSite($this->siteId);
        $ctx = $this->app->make(ExecutionContext::class);
        $this->app->make(CreatePage::class)->handle($ctx, $owner, static fn (): array => [
            'title' => 'Ability Page',
            'slug' => 'ability-page',
            'operationKey' => 'r14-ability-page-1',
            'locale' => 'ru',
            'description' => 'Ability check',
            'index' => true,
        ]);

        $issued = $this->app->make(AgentTokenStore::class)->issue(
            installationId: $this->installationId,
            delegatingUser: $owner,
            agentClientId: 'readonly-bot',
            abilities: ['cms.document.read'],
        );

        $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'cms.page.list', 'arguments' => []],
        ], [
            'Authorization' => 'Bearer '.$issued->plainTextToken,
        ])->assertStatus(200);

        $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'cms.page.create_draft',
                'arguments' => [
                    'title' => 'Blocked',
                    'slug' => 'blocked',
                    'operationKey' => 'r14-blocked-1',
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$issued->plainTextToken,
        ])
            ->assertStatus(403)
            ->assertJson(['code' => 'operations.access_denied']);
    }
}
