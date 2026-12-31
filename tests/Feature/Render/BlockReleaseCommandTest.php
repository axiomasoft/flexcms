<?php

declare(strict_types=1);

namespace Tests\Feature\Render;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Identity\Models\StaffUser;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Exceptions\BlockReleaseUnavailableException;
use Flex\Render\Release\BlockReleases;
use Flex\Render\RenderServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;

/** The deployed path from module sources to a working editor: compile a release, bind it, create a page. */
final class BlockReleaseCommandTest extends AssembledAppTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/flex-blocks-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/themes/base', 0755, true);
        file_put_contents($this->directory.'/themes/base/theme.json', '{"key":"base","parent":null,"defaults":[],"tokens":{"--site-paper":"#ffffff"}}');
        $css = "html{margin:0}\n";
        mkdir($this->directory.'/themeply/dist', 0755, true);
        file_put_contents($this->directory.'/themeply/dist/reset.css', $css);
        file_put_contents($this->directory.'/themeply/package.json', '{"name":"@themeply/css","exports":{"./reset.css":"./dist/reset.css"}}');
        $this->app['config']->set('flex-render.themes_path', $this->directory.'/themes');
        $this->app['config']->set('flex-render.themes', ['base']);
        $this->app['config']->set('flex-render.themeply.path', $this->directory.'/themeply');
        $this->app['config']->set('flex-render.themeply.sha256', hash('sha256', $css));
        $this->app->instance(BlockReleases::class, new BlockReleases($this->directory.'/releases', $this->directory.'/views', $this->directory.'/assets'));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_compiled_release_becomes_the_bound_registry(): void
    {
        self::assertFalse($this->app->make(BlockReleases::class)->hasActive());
        try {
            $this->app->make(BlockRegistry::class);
            self::fail('Expected BlockReleaseUnavailableException before compiling a block release.');
        } catch (BlockReleaseUnavailableException $error) {
            self::assertSame('block_release_missing', $error->getMessage());
        }
        self::assertSame(0, Artisan::call('flex:blocks:compile', ['release' => 'r1']), Artisan::output());

        $registry = $this->bootRelease();
        self::assertSame('r1', $registry->releaseId);
        self::assertArrayHasKey('core.hero', $registry->blocks);
        self::assertArrayHasKey('chat.widget', $registry->blocks);
        self::assertSame(['base'], array_keys($registry->themes));
    }

    public function test_failed_build_keeps_the_active_release(): void
    {
        self::assertSame(0, Artisan::call('flex:blocks:compile', ['release' => 'r1']), Artisan::output());
        self::assertSame(1, Artisan::call('flex:blocks:compile', ['release' => 'r1', '--json' => true]));
        self::assertStringContainsString('release_already_exists', Artisan::output());

        $this->app['config']->set('flex-render.themeply.sha256', str_repeat('0', 64));
        self::assertSame(1, Artisan::call('flex:blocks:compile', ['release' => 'r2']));

        self::assertSame('r1', $this->bootRelease()->releaseId);
    }

    public function test_editor_creates_a_page_on_the_compiled_release(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['content', 'publication'] as $package) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $root.'/packages/'.$package.'/database/migrations/tenant', '--realpath' => true, '--force' => true]), Artisan::output());
        }
        self::assertSame(0, Artisan::call('flex:blocks:compile', ['release' => 'r1']), Artisan::output());
        $this->bootRelease();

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
        $this->enterSite($this->siteId);
        $staff = $this->createStaff();
        $this->app->make(AzGuard::class)->panel('admin')->for($staff)->grantPermission('cms.document.write', on: AssignmentScopeRef::of('site', $this->siteId));
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        $this->postJson('https://main.example.test/admin/content/pages', ['title' => 'Первая', 'slug' => 'first', 'operationKey' => 'page-1'])
            ->assertStatus(201)
            ->assertJsonStructure(['nodeId', 'editorUrl']);

        $this->get('https://main.example.test/first')->assertStatus(404)->assertSee('Page Not Found');
    }

    /** What the next process does on boot: the provider finds the active release and binds it. */
    private function bootRelease(): BlockRegistry
    {
        (new RenderServiceProvider($this->app))->register();

        return $this->app->make(BlockRegistry::class);
    }
}
