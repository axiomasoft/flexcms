<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Flex\Content\CreatePage;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Identity\Tokens\AgentTokenStore;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Release\BlockReleases;
use Flex\Render\RenderServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;

/**
 * T-03 Acceptance Test (assembled PG17 app, zero container doubles):
 * - All 13 Content & Publication operations are registered in OperationRegistry::all('v2').
 * - Running cms.page.list via HTTP (/api/v2/cms/pages), MCP (/mcp/v1), and CLI (flex:op:run)
 *   produces identical results, identical denials, and identical sys_audit_log entries.
 * - AI agent publish denial is enforced identically across HTTP, MCP, and CLI with dual-identity audit.
 */
final class AssembledOperationParityTest extends AssembledAppTestCase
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

        $this->directory = sys_get_temp_dir().'/flex-op-parity-'.bin2hex(random_bytes(6));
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

    public function test_registry_contains_all_thirteen_content_and_publication_operations(): void
    {
        $registry = $this->app->make(OperationRegistry::class);
        $ids = array_map(static fn (Operation $op): string => $op->id, $registry->all('v2'));

        foreach ([
            'cms.blueprint.list',
            'cms.page.list',
            'cms.page.get',
            'cms.page.create_draft',
            'cms.page.save_draft',
            'cms.page.save_seo',
            'cms.block.catalog',
            'cms.site.inspect',
            'cms.release.impact',
            'cms.seo.audit',
            'cms.redirect.upsert',
            'cms.release.request_approval',
            'cms.release.publish',
        ] as $expectedId) {
            self::assertContains($expectedId, $ids, "Expected {$expectedId} in OperationRegistry::all('v2').");
        }
    }

    public function test_http_mcp_and_cli_share_result_denial_and_audit_parity(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $unprivileged = $this->createStaff();
        $tokenStore = $this->app->make(AgentTokenStore::class);
        $ownerToken = $tokenStore->issue($this->installationId, $owner, 'parity-agent-1', 'Parity Owner Agent')->plainTextToken;
        $unprivToken = $tokenStore->issue($this->installationId, $unprivileged, 'parity-agent-unpriv', 'Parity Unprivileged Agent')->plainTextToken;

        $this->enterSite($this->siteId);
        $ctx = $this->app->make(ExecutionContext::class);
        $this->app->make(CreatePage::class)->handle($ctx, $owner, static fn (): array => [
            'title' => 'Parity Page',
            'slug' => 'parity-page',
            'operationKey' => 't03-parity-create-1',
            'locale' => 'ru',
            'description' => 'Parity test',
            'index' => true,
        ]);

        // 1. Authorized staff: HTTP, MCP, and CLI return identical payload and audit rows.
        $this->actingAs($owner, StaffUser::AUTH_GUARD);

        $httpOk = $this->getJson('https://main.example.test/api/v2/cms/pages')
            ->assertStatus(200)
            ->json('data');

        $mcpOk = $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'cms.page.list', 'arguments' => []],
        ], [
            'Authorization' => 'Bearer '.$ownerToken,
        ])
            ->assertStatus(200)
            ->json('result.structuredContent');

        $this->enterSite($this->siteId);
        $cliExit = Artisan::call('flex:op:run', [
            'operation' => 'cms.page.list',
            '--principal-id' => $owner->principalId(),
            '--json' => true,
        ]);
        $cliRaw = trim(Artisan::output());
        self::assertSame(0, $cliExit, $cliRaw);
        $cliPayload = json_decode($cliRaw, true, 512, JSON_THROW_ON_ERROR);
        $cliOk = $cliPayload['data'] ?? null;

        self::assertSame($httpOk, $mcpOk, 'HTTP and MCP cms.page.list responses must match identically.');
        self::assertSame($httpOk, $cliOk, 'HTTP and CLI cms.page.list responses must match identically.');
        self::assertSame(1, $httpOk['count'] ?? null);

        $allowedAudits = DB::table('sys_audit_log')
            ->where('action', 'operation.cms.page.list')
            ->whereRaw("context->>'outcome' = 'allowed'")
            ->pluck('context')
            ->map(static fn (mixed $json): string => (string) (json_decode((string) $json, true)['channel'] ?? ''))
            ->all();
        sort($allowedAudits);
        self::assertSame(['cli', 'http', 'mcp'], $allowedAudits);

        // 2. Unauthorized staff: HTTP, MCP, and CLI all deny with 403 operations.access_denied and audit denied.
        DB::table('sys_audit_log')->delete();
        $this->actingAs($unprivileged, StaffUser::AUTH_GUARD);

        $this->getJson('https://main.example.test/api/v2/cms/pages')->assertStatus(403);

        $mcpDenied = $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'cms.page.list', 'arguments' => []],
        ], [
            'Authorization' => 'Bearer '.$unprivToken,
        ])->assertStatus(403)->json();
        self::assertSame('operations.access_denied', $mcpDenied['code'] ?? null);

        $this->enterSite($this->siteId);
        $cliDeniedExit = Artisan::call('flex:op:run', [
            'operation' => 'cms.page.list',
            '--principal-id' => $unprivileged->principalId(),
            '--json' => true,
        ]);
        $cliDeniedRaw = trim(Artisan::output());
        self::assertSame(1, $cliDeniedExit, $cliDeniedRaw);
        $cliDeniedPayload = json_decode($cliDeniedRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(403, $cliDeniedPayload['status'] ?? null);
        self::assertSame('operations.access_denied', $cliDeniedPayload['errorCode'] ?? null);

        $deniedAudits = DB::table('sys_audit_log')
            ->where('action', 'operation.cms.page.list')
            ->whereRaw("context->>'outcome' = 'denied'")
            ->pluck('context')
            ->map(static fn (mixed $json): string => (string) (json_decode((string) $json, true)['channel'] ?? ''))
            ->all();
        sort($deniedAudits);
        self::assertSame(['cli', 'http', 'mcp'], $deniedAudits);

        // 3. AI agent publish denial parity: HTTP, MCP, and CLI all return 403 and log dual identity.
        DB::table('sys_audit_log')->delete();
        $this->actingAs($owner, StaffUser::AUTH_GUARD);

        $this->postJson('https://main.example.test/api/v2/cms/releases/publish', ['theme' => 'agency'], [
            'X-Agent-Client-Id' => 'parity-agent-1',
        ])->assertStatus(403);

        $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'cms.release.publish', 'arguments' => ['theme' => 'agency']],
        ], [
            'Authorization' => 'Bearer '.$ownerToken,
        ])->assertStatus(403);

        $this->enterSite($this->siteId);
        $cliAiExit = Artisan::call('flex:op:run', [
            'operation' => 'cms.release.publish',
            '--principal-kind' => 'ai_agent',
            '--principal-id' => $owner->principalId(),
            '--agent-client-id' => 'parity-agent-1',
            '--delegating-user-id' => $owner->principalId(),
            '--json' => true,
        ]);
        $cliAiRaw = trim(Artisan::output());
        self::assertSame(1, $cliAiExit, $cliAiRaw);
        $cliAiPayload = json_decode($cliAiRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(403, $cliAiPayload['status'] ?? null);

        $aiAudits = DB::table('sys_audit_log')
            ->where('action', 'operation.cms.release.publish')
            ->where('actor_kind', 'ai_agent')
            ->where('agent_client_id', 'parity-agent-1')
            ->where('delegating_user_id', $owner->principalId())
            ->whereRaw("context->>'outcome' = 'denied'")
            ->pluck('context')
            ->map(static fn (mixed $json): string => (string) (json_decode((string) $json, true)['channel'] ?? ''))
            ->all();
        sort($aiAudits);
        self::assertSame(['cli', 'http', 'mcp'], $aiAudits);
    }
}
