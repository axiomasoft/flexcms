<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Exceptions\StaleEpochJobException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Media\Delivery\MediaSiteContextResolver;
use Flex\Setup\SyncRestoreEpoch;
use Flex\Site\Http\TrustHostsMiddleware;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssembledAppTestCase;

/** Real requests through the assembled route table: which site they run in, and who they run as. */
final class SiteRequestContextTest extends AssembledAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId));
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
    }

    public function test_every_site_route_resolves_its_site_first(): void
    {
        $checked = 0;
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            if (preg_match('/^(content|publication|forms|filament\.admin)\./', $name) !== 1) {
                continue;
            }
            $middleware = array_values(array_filter($route->gatherMiddleware(), static fn (mixed $entry): bool => $entry !== 'panel:admin'));
            self::assertSame(TrustHostsMiddleware::class, $middleware[0] ?? null, $name);
            $checked++;
        }
        self::assertGreaterThan(20, $checked);
    }

    public function test_unknown_host_is_misdirected(): void
    {
        foreach (['/', '/robots.txt', '/admin/approvals/1'] as $path) {
            $this->get('https://unknown.example.test'.$path)->assertStatus(421);
        }
    }

    public function test_uninstalled_deployment_serves_no_site(): void
    {
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation(''));

        $this->get('https://main.example.test/robots.txt')->assertStatus(421);
    }

    public function test_staff_route_runs_as_panel_staff_inside_the_requested_site(): void
    {
        $url = 'https://main.example.test/admin/approvals/1';
        $this->getJson($url)->assertStatus(401);

        $this->actingAs($this->createStaff(), StaffUser::AUTH_GUARD);
        $this->app->make('auth')->shouldUse('web');
        $this->getJson($url)->assertStatus(400)->assertJsonPath('code', 'missing_elicitation_token');

        $context = $this->app->make(ContextStateHolder::class)->require();
        self::assertSame($this->siteId, $context->scope->scopeId);
        self::assertSame('main', $context->tenantId, 'tenant is the account that owns the site');
        self::assertSame($context, $this->app->make(ExecutionContext::class));
    }

    public function test_media_urls_resolve_the_site_by_handle(): void
    {
        $context = $this->app->make(MediaSiteContextResolver::class)->resolveByHandle('main');
        self::assertSame($this->siteId, $context?->scope->scopeId);
        self::assertSame('main', $context->tenantId);

        $this->get('https://main.example.test/files/unknown/logo.png')->assertStatus(404);
    }

    public function test_queued_job_never_inherits_the_context_of_the_previous_job(): void
    {
        $holder = $this->app->make(ContextStateHolder::class);
        $withoutSite = Context::dehydrate();
        $this->enterSite($this->siteId);
        $withSite = Context::dehydrate();
        $holder->reset();

        Context::hydrate($withSite);
        self::assertSame($this->siteId, $holder->require()->scope->scopeId);
        self::assertTrue($this->app->bound(ExecutionContext::class));

        Context::hydrate($withoutSite);
        self::assertFalse($holder->isBound());
        self::assertFalse($this->app->bound(ExecutionContext::class));
    }

    public function test_queued_context_from_stale_restore_epoch_is_rejected_by_hydrate(): void
    {
        $holder = $this->app->make(ContextStateHolder::class);
        $this->enterSite($this->siteId);
        $stalePayload = Context::dehydrate();
        $holder->reset();

        $newEpoch = str_repeat('b', 64);
        $this->app->make(SyncRestoreEpoch::class)->handle($newEpoch);
        self::assertSame($newEpoch, getenv('FLEXCMS_RESTORE_EPOCH'));
        self::assertSame($newEpoch, $this->app->make(ConfiguredInstallation::class)->restoreEpoch);

        try {
            Context::hydrate($stalePayload);
            self::fail('Expected StaleEpochJobException for stale restore_epoch payload.');
        } catch (StaleEpochJobException $e) {
            self::assertSame(ConfiguredInstallation::INITIAL_EPOCH, $e->actualEpoch);
            self::assertSame($newEpoch, $e->expectedEpoch);
        }
        self::assertFalse($holder->isBound());
        self::assertFalse($this->app->bound(ExecutionContext::class));

        $holder->bind(new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->installationId, 'site', $this->siteId),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: $newEpoch,
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        ));
        $freshPayload = Context::dehydrate();
        $holder->reset();

        Context::hydrate($freshPayload);
        self::assertSame($this->siteId, $holder->require()->scope->scopeId);
        self::assertSame($newEpoch, $holder->require()->restoreEpoch);
    }

    public function test_admin_login_and_guest_redirect_and_unknown_host(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertSame(
            0,
            Artisan::call('migrate', [
                '--path' => $root.'/core/foundation/database/migrations/tenant',
                '--realpath' => true,
                '--force' => true,
            ]),
            Artisan::output(),
        );
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['account_id' => (string) Str::uuid7()]);

        $this->get('https://main.example.test/admin/login')
            ->assertStatus(200)
            ->assertSee('type="password"', false)
            ->assertSee('<form', false);

        $this->get('https://unknown.example.test/admin/login')
            ->assertStatus(421);

        $this->get('https://main.example.test/admin')
            ->assertStatus(302)
            ->assertRedirect('https://main.example.test/admin/login');
    }

    public function test_staff_pages_list_enforces_packman_and_azguard_site_grants(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ([
            '/core/foundation/database/migrations/tenant',
            '/packages/content/database/migrations/tenant',
        ] as $path) {
            self::assertSame(
                0,
                Artisan::call('migrate', [
                    '--path' => $root.$path,
                    '--realpath' => true,
                    '--force' => true,
                ]),
                Artisan::output(),
            );
        }
        $accountId = (string) Str::uuid7();
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['account_id' => $accountId]);

        $otherSiteId = $this->createSite('other-admin-site');
        DB::table('cms_documents')->insert([
            [
                'installation_id' => $this->installationId,
                'site_id' => $this->siteId,
                'document_id' => (string) Str::uuid7(),
                'handle' => 'active-site-page',
                'kind' => 'page',
                'sort_order' => 0,
                'lock_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'installation_id' => $this->installationId,
                'site_id' => $otherSiteId,
                'document_id' => (string) Str::uuid7(),
                'handle' => 'other-site-page',
                'kind' => 'page',
                'sort_order' => 0,
                'lock_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $staff = $this->createStaff();
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        // No grant -> 403
        $this->get('https://main.example.test/admin/pages')->assertStatus(403);

        // Site owner grant -> 200 and only active site's documents visible
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);
        $this->get('https://main.example.test/admin/pages')
            ->assertStatus(200)
            ->assertSee('active-site-page')
            ->assertDontSee('other-site-page');

        // Deactivated staff -> 403 even with stored grant
        $staff->forceFill(['is_active' => false])->save();
        $this->actingAs($staff, StaffUser::AUTH_GUARD);
        $this->get('https://main.example.test/admin/pages')->assertStatus(403);
    }
}
