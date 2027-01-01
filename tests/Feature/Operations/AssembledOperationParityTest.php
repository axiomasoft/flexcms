<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\CreatePage;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Identity\Tokens\AgentTokenStore;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Contracts\EffectiveCapabilities;
use Flex\Operations\Versioning\Contracts\ApiProfiles;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\CompilesCmsBlocks;

/**
 * T-03 Acceptance Test (assembled PG17 app, zero container doubles):
 * - All 13 Content & Publication operations are registered in OperationRegistry::all('v2').
 * - Running cms.page.list via HTTP (/api/v2/cms/pages), MCP (/mcp/v1), and CLI (flex:op:run)
 *   produces identical results, identical denials, and identical sys_audit_log entries.
 * - AI agent publish denial is enforced identically across HTTP, MCP, and CLI with dual-identity audit.
 */
final class AssembledOperationParityTest extends AssembledAppTestCase
{
    use CompilesCmsBlocks;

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
        $this->compileCmsBlocks($this->directory);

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

        foreach (['forms.submit', 'seo.meta.update', 'seo.redirect.upsert'] as $private) {
            self::assertNull($registry->find('v2', $private));
        }
        $create = $registry->find('v2', 'cms.page.create_draft');
        self::assertNotNull($create);
        self::assertSame($create, $registry->match('v2', 'POST', '/cms/pages')[0]);
        self::assertSame(201, $create->successStatus);
        self::assertSame(OperationMode::Command, $create->mode);
        self::assertSame(IdempotencyRequirement::Optional, $create->idempotency);
        self::assertSame('tenant_transactional', $create->effectMode);
        self::assertSame(5_000, $create->defaultTimeoutMs);
        self::assertFalse($registry->find('v2', 'cms.page.save_seo')?->mcp);
        self::assertTrue($registry->find('v2', 'cms.release.request_approval')?->requiresElicitation);
        self::assertTrue($registry->find('v2', 'cms.release.publish')?->destructiveHint);
    }

    public function test_discovery_and_snapshot_cover_the_same_installed_contracts_as_dispatch(): void
    {
        $registry = $this->app->make(OperationRegistry::class);
        $profiles = $this->app->make(ApiProfiles::class);
        $profile = $profiles->make();
        self::assertSame($profile, $this->app->make(ApiProfiles::class)->make());
        self::assertSame($registry->fingerprint(), $profile->registryFingerprint);
        self::assertSame($profile->fingerprint(), $this->app->make(EffectiveCapabilities::class)->fingerprint());
        self::assertCount(count($registry->all('v2')), $profile->operations);
        self::assertContains('cms.release.publish', array_column($profile->operations, 'id'));
        foreach ($profile->operations as $operation) {
            self::assertSame($operation, $registry->find('v2', $operation->id));
        }

        // Webhooks is optional. A plain CMS build must still be able to
        // produce and verify a deterministic API snapshot.
        $directory = $this->directory.'/contracts';
        self::assertSame(0, Artisan::call('flex:operations:snapshot', ['directory' => $directory]), Artisan::output());
        self::assertSame(0, Artisan::call('flex:operations:snapshot', ['directory' => $directory, '--check' => true]), Artisan::output());
        $files = new Filesystem;
        $manifest = $files->json($directory.'/manifest.json');
        self::assertSame($profile->fingerprint(), $manifest['contract_fingerprint']);
        self::assertSame($registry->fingerprint(), $manifest['registry_fingerprint']);
        $operations = $files->json($directory.'/operations.json');
        self::assertSame(array_column($profile->operations, 'contractHash', 'id'), array_column($operations, 'contract_hash', 'id'));
        /** @var array{paths: array<string, array<string, array{operationId: string}>>} $openApi */
        $openApi = $files->json($directory.'/openapi.json');
        foreach ($profile->operations as $operation) {
            self::assertSame($operation->id, $openApi['paths'][$operation->path][strtolower($operation->method)]['operationId']);
        }
    }

    public function test_public_discovery_never_exports_admin_or_private_contracts_even_to_a_staff_session(): void
    {
        $base = 'https://main.example.test/api';
        $this->getJson($base)->assertOk()->assertJsonPath('links.openapi', '/api/v2/openapi.json');
        $this->getJson($base.'/v2/capabilities')->assertUnauthorized();

        $guest = $this->getJson($base.'/v2/openapi.json')->assertOk();
        $guest->assertJsonPath('info.version', 'v2');
        $guest->assertJsonPath('servers.0.url', '/api/v2');
        $guest->assertJsonMissingPath('paths./cms/pages');
        foreach (['cms.document.write', 'cms.release.publish', 'forms.submit', 'seo.meta.update', 'seo.redirect.upsert'] as $hidden) {
            $guest->assertDontSee($hidden, false);
        }

        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $this->actingAs($owner, StaffUser::AUTH_GUARD);
        $this->getJson($base.'/v2/openapi.json')->assertOk()->assertExactJson($guest->json());
        $capabilities = $this->getJson($base.'/v2/capabilities')->assertOk();
        self::assertTrue($capabilities->headers->hasCacheControlDirective('no-store'));
        self::assertSame([], $capabilities->json('capabilities'));
    }

    public function test_agent_header_only_delegates_current_staff_and_cannot_relabel_a_bearer(): void
    {
        $staff = $this->createStaff();
        $resolver = $this->app->make(PrincipalResolver::class);
        $requestFor = static function (Principal $principal, bool $fallback = false): Request {
            $request = Request::create('/api/v2/cms/pages');
            $request->headers->set('X-Agent-Client-Id', 'requested-client');
            $request->setUserResolver(static fn (?string $guard = null): ?Principal => $fallback && $guard === 'staff' ? null : $principal);

            return $request;
        };

        // A shared identifier never transfers the staff role to a different guard or subject.
        foreach ([
            AccessPrincipal::customer($staff->id, $this->installationId),
            AccessPrincipal::apiKey($staff->id, $this->installationId, ['*']),
            AccessPrincipal::staff($staff->id, (string) Str::uuid7()),
            (clone $staff)->forceFill(['is_active' => false]),
            (clone $staff)->forceFill(['installation_id' => (string) Str::uuid7()]),
        ] as $other) {
            $request = $requestFor($other);
            self::assertNull($resolver->resolve($request));
            self::assertFalse($request->attributes->has('flex.client_id'));
        }
        self::assertNull($resolver->resolve($requestFor($staff, fallback: true)));
        $ambiguous = $requestFor($staff);
        $ambiguous->headers->set('X-Agent-Client-Id', ['first', 'second']);
        self::assertNull($resolver->resolve($ambiguous));

        $reader = AccessPrincipal::staff($staff->id, $this->installationId, ['cms.document.read']);
        $delegated = $resolver->resolve($requestFor($reader));
        self::assertInstanceOf(AccessPrincipal::class, $delegated);
        self::assertSame($staff->id, $delegated->delegatingUserId);
        self::assertSame($reader->abilities, $delegated->abilities);

        $tokens = $this->app->make(AgentTokenStore::class);
        $issued = $tokens->issue($this->installationId, $staff, 'verified-client', abilities: $reader->abilities);
        $agent = $tokens->authenticate($issued->plainTextToken, $this->installationId, $this->installationId);
        self::assertInstanceOf(AccessPrincipal::class, $agent);
        $request = $requestFor(new AgentPrincipalIdentity($agent), fallback: true);
        self::assertSame($agent, $resolver->resolve($request));
        self::assertSame('verified-client', $request->attributes->get('flex.client_id'));
        $request->attributes->set('flex.client_id', 'conflicting-client');
        self::assertNull($resolver->resolve($request));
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
