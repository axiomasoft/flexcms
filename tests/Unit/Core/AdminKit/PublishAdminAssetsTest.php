<?php

declare(strict_types=1);

namespace Tests\Unit\Core\AdminKit;

use Flex\AdminKit\Assets\AdminAsset;
use Flex\AdminKit\Assets\AdminAssetRegistry;
use Flex\AdminKit\Console\MakeAdminPageCommand;
use Flex\AdminKit\Console\MakeModuleCommand;
use Flex\AdminKit\Console\PublishAdminAssetsCommand;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Seo\SeoModule;
use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PublishAdminAssetsTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms-admin-assets-'.bin2hex(random_bytes(5));
        mkdir($this->tmpDir.'/pkg/resources/admin-dist', 0755, true);
        mkdir($this->tmpDir.'/pub', 0755, true);
        mkdir($this->tmpDir.'/cache', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    public function test_publishes_layered_css_and_js_with_sri_and_atomic_manifest_outside_public(): void
    {
        $jsFile = $this->tmpDir.'/pkg/resources/admin-dist/seo-preview.js';
        $cssFile = $this->tmpDir.'/pkg/resources/admin-dist/seo-preview.css';
        file_put_contents($jsFile, 'console.log("seo");');
        file_put_contents($cssFile, '@layer flexcms-seo { [data-seo] { display: block; } }');

        $manifestPath = $this->tmpDir.'/cache/flex-admin-assets.php';
        $registry = (new AdminAssetRegistry($manifestPath))
            ->register(AdminAsset::script('flexcms/seo', 'seo-preview', 'resources/admin-dist/seo-preview.js', ['admin']), $this->tmpDir.'/pkg')
            ->register(AdminAsset::style('flexcms/seo', 'seo-preview-css', 'resources/admin-dist/seo-preview.css', ['admin']), $this->tmpDir.'/pkg');

        $manifest = $registry->publish($this->tmpDir.'/pub', $manifestPath);
        self::assertCount(2, $manifest);
        self::assertFileExists($manifestPath);
        self::assertFileDoesNotExist($this->tmpDir.'/pub/manifest.json');

        $expectedJsSri = 'sha384-'.base64_encode(hash('sha384', 'console.log("seo");', true));
        self::assertSame($expectedJsSri, $manifest['flexcms/seo:seo-preview']['integrity']);

        $html = $registry->renderHeadTags('admin', 'nonce-abc123', ['flexcms/seo']);
        self::assertStringContainsString('<script type="module"', $html);
        self::assertStringContainsString('integrity="'.$expectedJsSri.'"', $html);
        self::assertStringContainsString('nonce="nonce-abc123"', $html);
        self::assertStringContainsString('<link rel="stylesheet"', $html);
        self::assertStringContainsString('crossorigin="anonymous"', $html);

        // Panel & compiled module isolation.
        self::assertSame('', $registry->renderHeadTags('internal', 'nonce-abc123', ['flexcms/seo']));
        self::assertSame('', $registry->renderHeadTags('admin', 'nonce-abc123', ['flexcms/other']));
    }

    public function test_rejects_css_without_layer_unlayered_rules_php_traversal_symlink_and_public_manifest(): void
    {
        $registry = new AdminAssetRegistry($this->tmpDir.'/cache/flex-admin-assets.php');

        // 1. CSS without @layer.
        file_put_contents($this->tmpDir.'/pkg/resources/admin-dist/plain.css', '.bad { color: red; }');
        $this->expectRejected(fn (): array => $registry->publish($this->tmpDir.'/pub', $this->tmpDir.'/cache/m.php', [
            ['asset' => AdminAsset::style('flexcms/seo', 'plain', 'resources/admin-dist/plain.css'), 'packageRoot' => $this->tmpDir.'/pkg'],
        ]));

        // 2. CSS with @layer AND unlayered top-level rule.
        file_put_contents($this->tmpDir.'/pkg/resources/admin-dist/mixed.css', "@layer ok { .a { color: blue; } }\n.leak { color: red; }");
        $this->expectRejected(fn (): array => $registry->publish($this->tmpDir.'/pub', $this->tmpDir.'/cache/m.php', [
            ['asset' => AdminAsset::style('flexcms/seo', 'mixed', 'resources/admin-dist/mixed.css'), 'packageRoot' => $this->tmpDir.'/pkg'],
        ]));

        // 3. Executable .php file disguised as asset.
        file_put_contents($this->tmpDir.'/pkg/resources/admin-dist/evil.php', '<?php echo 1;');
        $this->expectRejected(fn (): array => $registry->publish($this->tmpDir.'/pub', $this->tmpDir.'/cache/m.php', [
            ['asset' => AdminAsset::script('flexcms/seo', 'evil', 'resources/admin-dist/evil.php'), 'packageRoot' => $this->tmpDir.'/pkg'],
        ]));

        // 4. Path traversal '..'.
        $this->expectRejected(fn (): array => $registry->publish($this->tmpDir.'/pub', $this->tmpDir.'/cache/m.php', [
            ['asset' => AdminAsset::script('flexcms/seo', 'trav', '../../etc/passwd.js'), 'packageRoot' => $this->tmpDir.'/pkg'],
        ]));

        // 5. Symlink asset.
        $target = $this->tmpDir.'/outside.js';
        file_put_contents($target, 'console.log("x");');
        $link = $this->tmpDir.'/pkg/resources/admin-dist/link.js';
        symlink($target, $link);
        $this->expectRejected(fn (): array => $registry->publish($this->tmpDir.'/pub', $this->tmpDir.'/cache/m.php', [
            ['asset' => AdminAsset::script('flexcms/seo', 'sym', 'resources/admin-dist/link.js'), 'packageRoot' => $this->tmpDir.'/pkg'],
        ]));

        // 6. Manifest path inside public/.
        file_put_contents($this->tmpDir.'/pkg/resources/admin-dist/ok.js', 'console.log("ok");');
        $this->expectRejected(fn (): array => $registry->publish($this->tmpDir.'/pub', $this->tmpDir.'/pub/manifest.php', [
            ['asset' => AdminAsset::script('flexcms/seo', 'ok', 'resources/admin-dist/ok.js'), 'packageRoot' => $this->tmpDir.'/pkg'],
        ]));
    }

    public function test_grace_period_gc_removes_only_expired_stale_hash_dirs(): void
    {
        $jsFile = $this->tmpDir.'/pkg/resources/admin-dist/app.js';
        file_put_contents($jsFile, 'console.log("v2");');

        $oldDir = $this->tmpDir.'/pub/flexcms-seo/0000000000000001';
        $recentDir = $this->tmpDir.'/pub/flexcms-seo/0000000000000002';
        mkdir($oldDir, 0755, true);
        mkdir($recentDir, 0755, true);
        file_put_contents($oldDir.'/app.js', 'v0');
        file_put_contents($recentDir.'/app.js', 'v1');
        $now = time();
        touch($oldDir, $now - 7200);
        touch($recentDir, $now - 60);

        $registry = new AdminAssetRegistry($this->tmpDir.'/cache/flex-admin-assets.php');
        $registry->publish(
            publicDir: $this->tmpDir.'/pub',
            manifestPath: $this->tmpDir.'/cache/flex-admin-assets.php',
            entries: [
                ['asset' => AdminAsset::script('flexcms/seo', 'app', 'resources/admin-dist/app.js'), 'packageRoot' => $this->tmpDir.'/pkg'],
            ],
            gracePeriodSeconds: 3600,
            nowTimestamp: $now,
        );

        self::assertDirectoryDoesNotExist($oldDir);
        self::assertDirectoryExists($recentDir);
    }

    public function test_publish_command_and_dx_generators_work(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        $events = new Dispatcher($app);
        $manifestPath = $this->tmpDir.'/cache/cmd-manifest.php';
        $registry = new AdminAssetRegistry($manifestPath);
        $app->instance(AdminAssetRegistry::class, $registry);

        $artisan = new ArtisanApplication($app, $events, 'test');
        $artisan->add($app->make(PublishAdminAssetsCommand::class));
        $artisan->add($app->make(MakeModuleCommand::class));
        $artisan->add($app->make(MakeAdminPageCommand::class));

        // Failing publish command on bad CSS returns non-zero.
        file_put_contents($this->tmpDir.'/pkg/resources/admin-dist/nolayer.css', 'body { color: black; }');
        $registry->register(AdminAsset::style('flexcms/bad', 'nolayer', 'resources/admin-dist/nolayer.css'), $this->tmpDir.'/pkg');
        $exitFail = $artisan->call('flex:admin:publish-assets', [
            '--public-dir' => $this->tmpDir.'/pub',
            '--manifest' => $manifestPath,
            '--json' => true,
        ]);
        self::assertSame(1, $exitFail);

        // DX generator: flex:make:module rejects invalid layers and accepts foundation|platform|cms
        foreach (['product', 'invalid'] as $invalidLayer) {
            $badExit = $artisan->call('flex:make:module', [
                'name' => 'bad-'.$invalidLayer,
                '--layer' => $invalidLayer,
                '--path' => $this->tmpDir.'/gen-packages',
                '--json' => true,
            ]);
            self::assertSame(1, $badExit);
            /** @var array{ok: bool, error: string} $badPayload */
            $badPayload = json_decode($artisan->output(), true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($badPayload['ok']);
            self::assertStringContainsString('foundation, platform, cms', $badPayload['error']);
            self::assertDirectoryDoesNotExist($this->tmpDir.'/gen-packages/bad-'.$invalidLayer);
        }

        $modExit = $artisan->call('flex:make:module', [
            'name' => 'partner-portal',
            '--prefix' => 'prt',
            '--layer' => 'platform',
            '--path' => $this->tmpDir.'/gen-packages',
            '--json' => true,
        ]);
        self::assertSame(0, $modExit);
        self::assertFileExists($this->tmpDir.'/gen-packages/partner-portal/src/PartnerPortalModule.php');
        /** @var array{extra: array{flexcms: array{layer: string}}} $modComposer */
        $modComposer = json_decode((string) file_get_contents($this->tmpDir.'/gen-packages/partner-portal/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('platform', $modComposer['extra']['flexcms']['layer']);

        $source = $this->tmpDir.'/gen-packages/partner-portal/src';
        require_once $source.'/PartnerPortalModule.php';
        require_once $source.'/Admin/PartnerPortalPanelContribution.php';
        require_once $source.'/PartnerPortalServiceProvider.php';
        $app->singleton(PanelContributionRegistry::class);
        $provider = 'Flex\\PartnerPortal\\PartnerPortalServiceProvider';
        self::assertTrue(is_subclass_of($provider, ServiceProvider::class));
        $app->register($provider);
        self::assertTrue($app->make(PanelContributionRegistry::class)->has('flexcms/partner-portal'));

        // DX generator: flex:make:admin-page generates page, view, and PanelContribution
        $pageExit = $artisan->call('flex:make:admin-page', [
            'name' => 'audit-report',
            '--path' => $this->tmpDir.'/gen-pages',
            '--views-path' => $this->tmpDir.'/gen-views',
            '--json' => true,
        ]);
        self::assertSame(0, $pageExit);
        self::assertFileExists($this->tmpDir.'/gen-pages/AuditReportPage.php');
        self::assertFileExists($this->tmpDir.'/gen-pages/AuditReportPanelContribution.php');
        self::assertFileExists($this->tmpDir.'/gen-views/audit-report.blade.php');
        self::assertStringNotContainsString('@island', (string) file_get_contents($this->tmpDir.'/gen-views/audit-report.blade.php'));
        $contributionSource = (string) file_get_contents($this->tmpDir.'/gen-pages/AuditReportPanelContribution.php');
        self::assertStringContainsString('NavTarget::page(AuditReportPage::class)', $contributionSource);
        self::assertStringContainsString('AuditReportPage::class', $contributionSource);
    }

    public function test_publish_command_excludes_uncompiled_modules_when_compiled_registry_exists(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        $events = new Dispatcher($app);
        $manifestPath = $this->tmpDir.'/cache/compiled-only-manifest.php';
        $pubDir = $this->tmpDir.'/pub-compiled-only';
        mkdir($pubDir, 0755, true);

        file_put_contents($this->tmpDir.'/pkg/resources/admin-dist/compiled.js', 'console.log("compiled");');
        file_put_contents($this->tmpDir.'/pkg/resources/admin-dist/uncompiled.js', 'console.log("uncompiled");');

        $storePath = $this->tmpDir.'/cache/flex-modules.php';
        $store = new CompiledRegistryStore($storePath);
        $store->write(new CompiledModules(
            schemaVersion: CompiledModules::SCHEMA_VERSION,
            stateEpoch: 1,
            containsClosures: false,
            discoveryOrder: DiscoverySource::orderedValues(),
            modules: [
                new ModuleDescriptor(
                    name: 'flexcms/seo',
                    class: SeoModule::class,
                    source: DiscoverySource::Official,
                ),
            ],
        ));
        $app->instance(CompiledRegistryStore::class, $store);

        $registry = (new AdminAssetRegistry($manifestPath))
            ->register(AdminAsset::script('flexcms/seo', 'compiled', 'resources/admin-dist/compiled.js', ['admin']), $this->tmpDir.'/pkg')
            ->register(AdminAsset::script('flexcms/uncompiled', 'uncompiled', 'resources/admin-dist/uncompiled.js', ['admin']), $this->tmpDir.'/pkg');
        $app->instance(AdminAssetRegistry::class, $registry);

        $artisan = new ArtisanApplication($app, $events, 'test');
        $artisan->add($app->make(PublishAdminAssetsCommand::class));

        $exitCode = $artisan->call('flex:admin:publish-assets', [
            '--public-dir' => $pubDir,
            '--manifest' => $manifestPath,
            '--json' => true,
        ]);
        self::assertSame(0, $exitCode);

        /** @var array<string, mixed> $manifest */
        $manifest = require $manifestPath;
        self::assertCount(1, $manifest);
        self::assertArrayHasKey('flexcms/seo:compiled', $manifest);
        self::assertArrayNotHasKey('flexcms/uncompiled:uncompiled', $manifest);
        self::assertDirectoryExists($pubDir.'/flexcms-seo');
        self::assertDirectoryDoesNotExist($pubDir.'/flexcms-uncompiled');
    }

    /** @param callable(): mixed $fn */
    private function expectRejected(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected InvalidArgumentException to be thrown.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
