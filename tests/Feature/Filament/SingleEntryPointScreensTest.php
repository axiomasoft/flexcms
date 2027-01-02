<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use AzGuard\AzGuard;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RestrictionResult;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Roles\Attributes\Role;
use AzGuard\Roles\BaseRole;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Filament\PageResource;
use Flex\Content\Models\Document;
use Flex\Content\SaveDraft;
use Flex\Extensions\Filament\ExtensionResource;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Panels\Http\Middleware\UsePanelSessionCookie;
use Flex\Publication\Filament\RedirectResource;
use Flex\Site\Models\Site;
use Flex\Site\Scopes\SiteAssignmentScope;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\RequireLivewireHeaders;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\AssertsQueryBudget;
use Tests\Support\CompilesCmsBlocks;

/**
 * Verifies T-06 Part 3 on the assembled application:
 * - Duplicate admin pages and editor routes do not exist.
 * - PageResource, RedirectResource, and ExtensionResource are the single entry points.
 * - Both handle and document_id resolve on /admin/pages/{record}/edit.
 * - POST /admin/content/pages returns editorUrl pointing at /admin/pages/{nodeId}/edit.
 */
final class SingleEntryPointScreensTest extends AssembledAppTestCase
{
    use AssertsQueryBudget;
    use CompilesCmsBlocks;

    private string $directory = '';

    protected function prepareAssembledApplication(Application $app): void
    {
        $app->bind(ProtectPage::class, QueryableProtectPage::class);
        $app->booting(static function () use ($app): void {
            $app->make(AzGuard::class)->configurePanel(
                'admin',
                static fn (PanelBuilder $panel): PanelBuilder => $panel
                    ->roles([PageReaderRole::class])
                    ->restrictions([ProtectPage::class]),
            );
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        foreach ([
            $root.'/core/foundation/database/migrations/tenant',
            $root.'/core/extensions/database/migrations',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        $this->directory = sys_get_temp_dir().'/flex-single-screens-'.bin2hex(random_bytes(6));
        $this->compileCmsBlocks($this->directory);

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

    public function test_livewire_updates_start_the_same_staff_session_as_the_admin_login(): void
    {
        $routes = array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            static fn (\Illuminate\Routing\Route $route): bool => $route->named('*livewire.update'),
        ));
        self::assertCount(1, $routes);
        $route = $routes[0];
        self::assertContains('web', $route->middleware());
        $middleware = Route::gatherRouteMiddleware($route);
        self::assertContains(UsePanelSessionCookie::class, $middleware);
        self::assertContains(StartSession::class, $middleware);
        self::assertLessThan(
            array_search(StartSession::class, $middleware, true),
            array_search(UsePanelSessionCookie::class, $middleware, true),
        );
        self::assertContains(RequireLivewireHeaders::class, $middleware);
        self::assertContains(PreventRequestForgery::class, $middleware);
    }

    public function test_deleted_duplicate_classes_and_routes_do_not_exist(): void
    {
        foreach ([
            'Flex\\Content\\Filament\\PagesPage',
            'Flex\\Content\\Filament\\PageEditorPage',
            'Flex\\Publication\\Filament\\RedirectsPage',
            'Flex\\Extensions\\Filament\\ExtensionsPage',
        ] as $deletedClass) {
            self::assertFalse(class_exists($deletedClass), "Deleted class {$deletedClass} must not exist.");
        }

        self::assertFalse(Route::has('content.editor.open'));
        self::assertSame('pages', PageResource::getSlug());
        self::assertSame('redirects', RedirectResource::getSlug());
        self::assertSame('extensions', ExtensionResource::getSlug());

        $staff = $this->grantAdminStaff();
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        foreach ([
            '/admin/pages-list',
            '/admin/redirects-legacy',
            '/admin/extensions-manage',
            '/admin/content/editor/test-node',
            '/admin/pages/test-node/visual',
        ] as $removedUrl) {
            $this->get('https://main.example.test'.$removedUrl)->assertStatus(404);
        }
    }

    public function test_surviving_resources_and_single_page_editor_resolve_by_handle_and_uuid(): void
    {
        $staff = $this->grantAdminStaff();
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        $created = $this->postJson('https://main.example.test/admin/content/pages', [
            'title' => 'Single Editor Page',
            'slug' => 'single-editor',
            'operationKey' => 't06-single-page-1',
        ])
            ->assertStatus(201)
            ->json();

        $nodeId = $created['nodeId'];
        self::assertIsString($nodeId);
        self::assertSame('/admin/pages/'.rawurlencode($nodeId).'/edit?locale=ru', $created['editorUrl']);

        $documentId = DB::table('cms_documents')
            ->where('installation_id', $this->installationId)
            ->where('site_id', $this->siteId)
            ->where('handle', $nodeId)
            ->value('document_id');
        self::assertIsString($documentId);

        $otherInstallationId = (string) Str::uuid7();
        DB::table('ext_packages')->insert([
            [
                'installation_id' => $this->installationId,
                'package_id' => 'acme/visible-ext',
                'version' => '1.0.0',
                'digest' => str_repeat('a', 64),
                'kind' => 'block',
                'status' => 'active',
                'publisher' => 'Acme',
                'renderer' => 'notice.v1',
                'installed_at' => now(),
            ],
            [
                'installation_id' => $otherInstallationId,
                'package_id' => 'acme/other-install-ext',
                'version' => '1.0.0',
                'digest' => str_repeat('b', 64),
                'kind' => 'block',
                'status' => 'active',
                'publisher' => 'Other',
                'renderer' => 'notice.v1',
                'installed_at' => now(),
            ],
        ]);

        $this->get('https://main.example.test/admin/pages')->assertStatus(200);
        $this->get('https://main.example.test/admin/publication/redirects')
            ->assertStatus(200)
            ->assertSee('Add redirect');
        $this->get('https://main.example.test/admin/extensions')
            ->assertStatus(200)
            ->assertSee('acme/visible-ext')
            ->assertDontSee('acme/other-install-ext');

        $this->get('https://main.example.test/admin/pages/'.rawurlencode($nodeId).'/edit?locale=ru')->assertStatus(200);
        $this->get('https://main.example.test/admin/pages/'.rawurlencode($documentId).'/edit?locale=ru')->assertStatus(200);
    }

    public function test_page_list_query_count_does_not_grow_with_the_number_of_documents(): void
    {
        $this->actingAs($this->grantAdminStaff(), StaffUser::AUTH_GUARD);
        $url = 'https://main.example.test/admin/pages';
        $firstId = $this->insertPage('first-page', $this->siteId);
        $this->insertPage('other-site-page', $this->createSite('other'));
        $this->insertPage('other-installation-page', $this->siteId, (string) Str::uuid7());
        $list = function (string $expected) use ($url, $firstId): void {
            Livewire::flushState();
            $this->get($url)->assertOk()
                ->assertSee($expected)
                ->assertSee('href="'.$url.'/'.$firstId.'/edit"', false)
                ->assertDontSee('other-site-page')
                ->assertDontSee('other-installation-page');
        };

        $list('first-page');
        $single = $this->captureQueryCount(fn () => $list('first-page'));
        for ($i = 1; $i < 50; $i++) {
            $this->insertPage('extra-page-'.$i, $this->siteId);
        }

        $many = $this->captureQueryCount(fn () => $list('extra-page-9'));
        self::assertSame($single, $many);
        self::assertLessThanOrEqual(56, $many);
    }

    #[TestWith([new QueryableProtectPage], 'exact SQL predicate')]
    #[TestWith([new QueryableProtectPage(false)], 'unsupported SQL predicate')]
    #[TestWith([new ProtectPage], 'no SQL adapter')]
    public function test_page_list_edit_links_require_update_and_recheck_it_on_navigation(ProtectPage $restriction): void
    {
        $this->app->instance(ProtectPage::class, $restriction);

        $base = 'https://main.example.test/admin/pages';
        $id = $this->insertPage('visible-page', $this->siteId);
        $edit = $base.'/'.$id.'/edit';
        $protected = $base.'/'.$this->insertPage('protected-page', $this->siteId).'/edit';
        $staff = $this->createStaff();
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $site = AssignmentScopeRef::of('site', $this->siteId);
        $grants->grantRole(PageReaderRole::class, on: $site);
        $grants->grantPermission('pages.update', on: $site);

        $this->actingAs($staff, StaffUser::AUTH_GUARD);
        $this->get($base)->assertOk()
            ->assertSee('visible-page')->assertSee('href="'.$edit.'"', false)
            ->assertSee('protected-page')->assertDontSee($protected, false);
        Livewire::flushState();
        $this->get($protected)->assertForbidden();

        $grants->revokePermission('pages.update', on: $site);
        Livewire::flushState();
        $this->get($edit)->assertForbidden();
        Livewire::flushState();
        $this->get($base)->assertOk()->assertSee('visible-page')->assertDontSee($edit, false);

        $this->actingAs($this->createStaff(), StaffUser::AUTH_GUARD);
        Livewire::flushState();
        $this->get($base)->assertForbidden();
    }

    #[TestWith([false, false], 'editable page and another site')]
    #[TestWith([true, true], 'protected page and another installation')]
    public function test_page_list_and_editor_check_the_same_document_when_uuids_repeat(bool $otherInstallation, bool $protected): void
    {
        $site = $otherInstallation ? $this->siteId : $this->createSite('other');
        $installation = $otherInstallation ? (string) Str::uuid7() : $this->installationId;
        $id = $this->insertPage('elsewhere', $site, $installation);
        $handle = $protected ? 'protected-page' : 'visible-page';
        $staff = $this->grantAdminStaff();
        $this->createDraftPage($id, $handle, $staff);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);
        $base = 'https://main.example.test/admin/pages';
        $edit = $base.'/'.$id.'/edit';
        $list = $this->get($base)->assertOk()->assertSee($handle)->assertDontSee('elsewhere');
        if ($protected) {
            $list->assertDontSee($edit, false);
        } else {
            $list->assertSee($edit, false);
        }
        Livewire::flushState();
        $this->get($edit)->assertStatus($protected ? 403 : 200);
        if (! $protected) {
            $this->assertEditorRestoresOnlyLocalDocument($staff, $base.'/'.$handle.'/edit', $id);
        }

        // A primary-key reread must be unambiguous regardless of PostgreSQL row order.
        $record = Document::query()->where('installation_id', $this->installationId)->where('site_id', $this->siteId)->whereKey($id)->sole();
        self::assertSame($handle, $record->newQuery()->whereKey($id)->sole()->handle);
    }

    private function assertEditorRestoresOnlyLocalDocument(StaffUser $staff, string $url, string $id): void
    {
        Livewire::flushState();
        $html = (string) $this->get($url)->assertOk()->baseResponse->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = null;
        foreach ($matches[1] as $encoded) {
            $value = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $json = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            if (array_key_exists('expectedLockVersion', $json['data'])) {
                $snapshot = $value;
                break;
            }
        }
        self::assertIsString($snapshot);

        // An unscoped UUID query can accidentally return the right row on a different PostgreSQL plan.
        DB::listen(static function (QueryExecuted $query) use ($id): void {
            if (str_contains($query->sql, 'cms_documents')) {
                self::assertNotSame([$id], $query->bindings);
            }
        });
        $base = 'https://main.example.test';
        $refresh = function (string $snapshot) use ($base, $url) {
            Livewire::flushState();

            return $this->postJson($base.Livewire::getUpdateUri(), [
                'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]],
            ], ['X-Livewire' => 'true', 'Origin' => $base, 'Referer' => $url]);
        };
        $next = $refresh($snapshot)->assertOk()->assertDontSee('elsewhere')->json('components.0.snapshot');
        self::assertIsString($next);

        // A previously valid handle can now point at another editable document.
        DB::beginTransaction();
        try {
            DB::table('cms_documents')->where('installation_id', $this->installationId)
                ->where('site_id', $this->siteId)->where('handle', 'visible-page')->update(['handle' => 'moved-page']);
            $this->insertPage('visible-page', $this->siteId);
            $refresh($next)->assertNotFound();
        } finally {
            DB::rollBack();
        }

        $this->app->make(AzGuard::class)->panel('admin')->for($staff)
            ->revokeRole('owner', on: AssignmentScopeRef::of('site', $this->siteId));
        $refresh($next)->assertForbidden()->assertDontSee('elsewhere');
    }

    public function test_page_authorization_only_loads_sites_in_the_configured_installation(): void
    {
        $other = (string) Str::uuid7();
        $this->insertForeignSite($other, $this->siteId);
        $id = (string) Str::uuid7();
        $staff = $this->grantAdminStaff();
        $this->createDraftPage($id, 'visible-page', $staff);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);
        $installations = [];
        Site::retrieved(static function (Site $site) use (&$installations): void {
            $installations[] = $site->installation_id;
        });

        $base = 'https://main.example.test/admin/pages';
        $this->get($base)->assertOk()->assertSee($base.'/'.$id.'/edit', false);
        Livewire::flushState();
        $this->get($base.'/'.$id.'/edit')->assertOk();
        self::assertSame([$this->installationId], array_values(array_unique($installations)));
    }

    public function test_document_site_is_matched_by_both_keys_for_lazy_eager_and_existence_queries(): void
    {
        $other = (string) Str::uuid7();
        $this->insertForeignSite($other, $this->siteId);
        $localId = $this->insertPage('visible-page', $this->siteId);
        $otherId = $this->insertPage('elsewhere', $this->siteId, $other);
        $local = Document::query()->whereKey($localId)->sole();
        self::assertSame($this->installationId, $local->site()->sole()->installation_id);
        $documents = Document::query()->with('site')->whereKey([$localId, $otherId])->get();
        self::assertCount(2, $documents);
        foreach ($documents as $document) {
            self::assertTrue($document->relationLoaded('site'));
            $site = $document->azguardContext();
            self::assertInstanceOf(Site::class, $site);
            self::assertSame($document->installation_id, $site->installation_id);
        }
        self::assertFalse(Document::query()->whereKey($localId)->whereRelation('site', 'installation_id', $other)->toBase()->exists());
    }

    public function test_site_assignment_denies_foreign_only_and_unconfigured_sites(): void
    {
        $other = (string) Str::uuid7();
        $site = (string) Str::uuid7();
        $this->insertForeignSite($other, $site);
        $scope = $this->app->make(SiteAssignmentScope::class);
        self::assertNull($scope->resolve(AssignmentScopeRef::of('site', $site)));
        $uninstalled = new SiteAssignmentScope(false, '');
        self::assertNull($uninstalled->resolve(AssignmentScopeRef::of('site', $this->siteId)));

        $document = (new Document)->newFromBuilder(['installation_id' => '', 'site_id' => $this->siteId]);
        self::assertNull($document->azguardContext());
        $document->load('site');
        self::assertNull($document->azguardContext());
    }

    private function createDraftPage(string $id, string $handle, StaffUser $staff): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        (new DocumentManager(DB::connection()))->create($scope, $handle, NodeKind::Page, 'ru', $handle, 'Active', documentId: $id);
        $this->app->make(SaveDraft::class)->saveDocument($scope, new DocumentDraftPatch($id, 'ru', 0, 'draft-collision', [
            'format' => 1,
            'schemaVersion' => 1,
            'nodeId' => $handle,
            'locale' => 'ru',
            'slug' => $handle,
            'seo' => ['title' => 'Active', 'index' => true],
            'slots' => ['main' => []],
        ]), $staff);
    }

    private function insertForeignSite(string $installation, string $site): void
    {
        DB::table('site_sites')->insert([
            'installation_id' => $installation,
            'site_id' => $site,
            'app_id' => ExecutionContext::defaultAppIdForInstallation($installation),
            'account_id' => $installation,
            'handle' => 'foreign-site',
            'title' => 'Foreign site',
            'default_locale' => 'ru',
            'enabled_locales' => '["ru"]',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertPage(string $handle, string $site, ?string $installationId = null): string
    {
        $documentId = (string) Str::uuid7();
        DB::table('cms_documents')->insert([
            'installation_id' => $installationId ?? $this->installationId,
            'site_id' => $site,
            'document_id' => $documentId,
            'handle' => $handle,
            'kind' => 'page',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $documentId;
    }

    private function grantAdminStaff(): StaffUser
    {
        $staff = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);

        return $staff;
    }
}

#[Role('page-reader')]
final class PageReaderRole extends BaseRole
{
    public function permissions(): array
    {
        return ['pages.view_any', 'pages.view'];
    }

    public function scopes(): array
    {
        return [SiteAssignmentScope::class];
    }
}

class ProtectPage implements Restriction
{
    public function key(): string
    {
        return 'protected_page';
    }

    public function appliesTo(AccessRequest $request, EvaluationContext $context): bool
    {
        return $request->permission()->local() === 'pages.update';
    }

    public function check(AccessRequest $request, EvaluationContext $context): RestrictionResult
    {
        $record = $request->resource();

        return $record instanceof Document && $record->handle === 'protected-page'
            ? RestrictionResult::deny('protected_page')
            : RestrictionResult::pass();
    }

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }
}

final class QueryableProtectPage extends ProtectPage implements FiltersAccessQueries
{
    public function __construct(private readonly bool $canProject = true) {}

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        if (! $this->appliesTo($request, $context) || $resourceType !== Document::class) {
            return AccessPredicate::pass();
        }

        return $this->canProject
            ? AccessPredicate::not(AccessPredicate::eq('handle', 'protected-page'))
            : AccessPredicate::unsupported();
    }
}
