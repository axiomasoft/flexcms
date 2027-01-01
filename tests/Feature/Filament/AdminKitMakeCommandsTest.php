<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

final class AdminKitMakeCommandsTest extends AssembledAppTestCase
{
    private string $tmpDir = '';

    /** @var list<PanelContribution> */
    private array $bootContributions = [];

    public function createApplication(): Application
    {
        $root = dirname(__DIR__, 3);
        /** @var Application $app */
        $app = require $root.'/bootstrap/app.php';
        $contributions = $this->bootContributions;
        if ($contributions !== []) {
            $app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry) use ($contributions): void {
                foreach ($contributions as $contribution) {
                    $registry->register($contribution);
                }
            });
        }
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', ['search_path' => self::SCHEMA] + TestEnvironment::pgConnectionConfig());

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flex-r04-make-'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);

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
        $this->bootContributions = [];
        if ($this->tmpDir !== '') {
            (new Filesystem)->deleteDirectory($this->tmpDir);
        }
        parent::tearDown();
    }

    public function test_make_module_validates_allowed_layers(): void
    {
        $packagesDir = $this->tmpDir.'/packages';

        $badJsonExit = Artisan::call('flex:make:module', [
            'name' => 'bad-mod',
            '--layer' => 'product',
            '--path' => $packagesDir,
            '--json' => true,
        ]);
        self::assertSame(1, $badJsonExit);
        /** @var array{ok: bool, error: string} $badPayload */
        $badPayload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($badPayload['ok']);
        self::assertStringContainsString('foundation', $badPayload['error']);
        self::assertStringContainsString('platform', $badPayload['error']);
        self::assertStringContainsString('cms', $badPayload['error']);
        self::assertDirectoryDoesNotExist($packagesDir.'/bad-mod');

        $badTextExit = Artisan::call('flex:make:module', [
            'name' => 'unknown-mod',
            '--layer' => 'unknown',
            '--path' => $packagesDir,
        ]);
        self::assertSame(1, $badTextExit);
        self::assertStringContainsString('foundation, platform, cms', Artisan::output());
        self::assertDirectoryDoesNotExist($packagesDir.'/unknown-mod');

        foreach (['foundation', 'platform', 'cms'] as $layer) {
            $name = 'sample-'.$layer;
            $exit = Artisan::call('flex:make:module', [
                'name' => $name,
                '--layer' => $layer,
                '--path' => $packagesDir,
                '--json' => true,
            ]);
            $output = Artisan::output();
            self::assertSame(0, $exit, $output);
            /** @var array{ok: bool, layer: string, files: list<string>} $payload */
            $payload = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($payload['ok']);
            self::assertSame($layer, $payload['layer']);

            /** @var array{extra: array{flexcms: array{layer: string}}} $composer */
            $composer = json_decode((string) file_get_contents($packagesDir.'/'.$name.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($layer, $composer['extra']['flexcms']['layer']);

            foreach ($payload['files'] as $file) {
                if (str_ends_with($file, '.php')) {
                    $lint = new Process([PHP_BINARY, '-l', $file]);
                    $lint->mustRun();
                }
            }
        }
    }

    public function test_make_admin_page_generates_panel_contribution_visible_in_filament_navigation_items(): void
    {
        $pagesDir = $this->tmpDir.'/pages';
        $viewsDir = $this->tmpDir.'/views';
        $namespace = 'Tests\\Generated\\R04';

        $exit = Artisan::call('flex:make:admin-page', [
            'name' => 'audit-report',
            '--namespace' => $namespace,
            '--group' => NavigationRegistry::GROUP_SYSTEM,
            '--path' => $pagesDir,
            '--views-path' => $viewsDir,
            '--json' => true,
        ]);
        $output = Artisan::output();
        self::assertSame(0, $exit, $output);

        /** @var array{ok: bool, class: class-string, contributionClass: class-string, files: list<string>, panelContribution: array{moduleId: string, pages: list<string>, navItemId: string, groupId: string}} $payload */
        $payload = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($payload['ok']);
        self::assertSame($namespace.'\\AuditReportPage', $payload['class']);
        self::assertSame($namespace.'\\AuditReportPanelContribution', $payload['contributionClass']);
        self::assertCount(3, $payload['files']);

        foreach ($payload['files'] as $file) {
            self::assertFileExists($file);
            if (str_ends_with($file, '.php')) {
                $lint = new Process([PHP_BINARY, '-l', $file]);
                $lint->mustRun();
            }
        }
        self::assertStringNotContainsString('@island', (string) file_get_contents($viewsDir.'/audit-report.blade.php'));

        require_once $pagesDir.'/AuditReportPage.php';
        require_once $pagesDir.'/AuditReportPanelContribution.php';

        $contributionClass = $payload['contributionClass'];
        self::assertTrue(is_a($contributionClass, ContributesToPanel::class, true));

        $contribution = $contributionClass::contribution();
        self::assertSame([$payload['class']], $contribution->pages);
        self::assertCount(1, $contribution->navItems);
        self::assertSame(NavTarget::KIND_PAGE, $contribution->navItems[0]->target->kind);
        self::assertSame($payload['class'], $contribution->navItems[0]->target->target);

        $this->bootContributions = [$contribution];
        $this->refreshApplication();
        $this->enterSite($this->siteId);

        $panel = Filament::getPanel('admin');
        self::assertInstanceOf(Panel::class, $panel);
        self::assertContains($payload['class'], $panel->getPages());

        $navigation = $this->app->make(NavigationRegistry::class);
        $matched = null;
        foreach ($navigation->filamentNavigationItems('admin') as $item) {
            if ($item->getLabel() === 'Audit Report') {
                $matched = $item;
                break;
            }
        }

        self::assertInstanceOf(NavigationItem::class, $matched);
        self::assertSame(NavigationRegistry::GROUP_SYSTEM, $matched->getGroup());
        self::assertFalse($matched->isVisible());

        $staff = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        self::assertTrue($matched->isVisible());
        self::assertStringEndsWith('/admin/audit-report', (string) $matched->getUrl());
    }
}
