<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Flex\Content\Filament\PageResource;
use Flex\Extensions\Filament\ExtensionResource;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Publication\Filament\RedirectResource;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Release\BlockReleases;
use Flex\Render\RenderServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;

/**
 * Verifies T-06 Part 3 on the assembled application:
 * - Duplicate admin pages and editor routes do not exist.
 * - PageResource, RedirectResource, and ExtensionResource are the single entry points.
 * - Both handle and document_id resolve on /admin/pages/{record}/edit.
 * - POST /admin/content/pages returns editorUrl pointing at /admin/pages/{nodeId}/edit.
 */
final class SingleEntryPointScreensTest extends AssembledAppTestCase
{
    private string $directory = '';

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

    private function grantAdminStaff(): StaffUser
    {
        $staff = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);

        return $staff;
    }
}
