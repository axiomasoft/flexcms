<?php

declare(strict_types=1);

namespace Tests\Feature\Render;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Content\CreatePage;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\Models\StaffUser;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\PrepareRelease;
use Flex\Publication\PublishRelease;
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
        foreach ([
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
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

    public function test_default_themes_compile_and_published_page_renders(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ([
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        // Reset config back to the real shipped defaults (`themes/agency`, `themes/showcase`, vendored `@themeply/css`).
        $this->app['config']->set('flex-render.themes_path', $root.'/themes');
        $this->app['config']->set('flex-render.themes', ['agency', 'showcase']);
        $this->app['config']->set('flex-render.themeply.path', $root.'/extra/vendors/themeply/packages/css');
        $this->app['config']->set('flex-render.themeply.sha256', 'df5408f98f9458ff32f3aa7744876b642c17b33909ac2272d6ed7d38401af3de');
        $this->app['config']->set('flex-render.themeply.commit', 'cd643b9987e0d7e1d6b18907e7c7459954d9b4b6');
        $this->app['config']->set('flex-render.themeply.lock', 'bfd0f6a0db77cbfaeb644577e2ef2f71b5349f93c3d43e5b12cbbb82c0cda73a');
        $this->app->instance(BlockReleases::class, new BlockReleases($this->directory.'/releases', $this->directory.'/views', $this->directory.'/assets', basePath: $root));

        self::assertSame(0, Artisan::call('flex:blocks:compile', ['release' => 'r1']), Artisan::output());

        /** @var array{releaseId: string, rootMap: array<string, string>} $pointer */
        $pointer = require $this->directory.'/releases/active.php';
        self::assertSame('r1', $pointer['releaseId']);
        self::assertSame('themes/agency', $pointer['rootMap']['theme:agency']);
        self::assertSame('themes/showcase', $pointer['rootMap']['theme:showcase']);
        self::assertSame('packages/blocks', $pointer['rootMap']['pkg:flexcms/blocks']);

        $registry = $this->bootRelease();
        self::assertSame('r1', $registry->releaseId);
        self::assertSame(['agency', 'showcase'], array_keys($registry->themes));
        self::assertArrayHasKey('core.hero', $registry->blocks);
        self::assertArrayHasKey('core.text-media', $registry->blocks);
        self::assertArrayHasKey('chat.widget', $registry->blocks);
        self::assertArrayHasKey('forms.contact', $registry->blocks);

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
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->createStaff();
        $azg = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $siteScope = AssignmentScopeRef::of('site', $this->siteId);
        $azg->grantPermission('cms.document.write', on: $siteScope);
        $azg->grantPermission('cms.document.publish', on: $siteScope);
        $azg->grantPermission('cms.publication.publish', on: $siteScope);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        $nodeId = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => 'r13-home',
            'slug' => 'first',
            'title' => 'Первая',
            'index' => true,
        ]);
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $nodeId,
            'ru',
            1,
            'r1',
            'r13-block',
            [[
                'op' => 'add',
                'slot' => 'main',
                'instance' => 'welcome',
                'type' => 'core.text-media',
                'variant' => 'default',
                'overrides' => ['heading' => 'Заголовок блока', 'text' => 'Текст опубликованной страницы.'],
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($nodeId, 'ru', $draft->version));
        $this->app['config']->set('corex.audit.enabled', false);
        $this->app->forgetInstance(CoreOptions::class);
        $this->app->forgetInstance(AuditLogger::class);
        $candidate = $this->app->make(PrepareRelease::class)->handle(
            $scope,
            $staff,
            new ChangeSet(null, [$nodeId => ['ru' => 1]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'r13-prepare',
        );
        $this->app->make(PublishRelease::class)->handle($scope, $staff, PublishInput::fromCandidate($candidate, 'r13-publish'));

        $this->get('https://main.example.test/first')
            ->assertStatus(200)
            ->assertSee('Первая')
            ->assertSee('Заголовок блока')
            ->assertSee('Текст опубликованной страницы.')
            ->assertSee('/assets/r1/theme-agency-');
    }

    public function test_without_active_release_content_and_public_pages_answer_503_release_unavailable(): void
    {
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
            ->assertStatus(503)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'release_unavailable');

        $this->get('https://main.example.test/')
            ->assertStatus(503)
            ->assertSee('release_unavailable');

        $this->getJson('https://main.example.test/api/v1/page?path=%2F')
            ->assertStatus(503)
            ->assertJsonPath('code', 'release_unavailable');

        $this->get('https://foreign.invalid/')
            ->assertStatus(421);
    }

    /** What the next process does on boot: the provider finds the active release and binds it. */
    private function bootRelease(): BlockRegistry
    {
        (new RenderServiceProvider($this->app))->register();

        return $this->app->make(BlockRegistry::class);
    }
}
