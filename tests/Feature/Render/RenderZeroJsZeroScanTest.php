<?php

declare(strict_types=1);

namespace Tests\Feature\Render;

use Examples\PickupDemo\Blocks\PickupPoints\Definition as PickupDefinition;
use Flex\Blocks\BlocksModule;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockPackageSource;
use Flex\Render\Data\BlockPresentation;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\PagePresentation;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\RenderMode;
use Flex\Render\RenderPage;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tenant\Enums\IsolationMode;

final class RenderZeroJsZeroScanTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/flexcms-j04-zero-js-'.bin2hex(random_bytes(5));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_j04_article_and_24_cards_render_with_zero_js_and_zero_catalog_scans(): void
    {
        $root = dirname(__DIR__, 3);
        $themeDir = $this->createTheme($this->tempDir.'/theme-base');
        $themeply = $this->createThemeply($this->tempDir.'/themeply');
        $cacheFile = $this->tempDir.'/bootstrap/cache/flex-blocks.php';
        $bladeDir = $this->tempDir.'/storage/framework/views';
        $assetsDir = $this->tempDir.'/public/assets';

        $compiled = (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 'j04-r1',
            baseRelease: 'j04-r1',
            profile: 'studio',
            sources: [
                new BlockPackageSource((new BlocksModule)->manifest(), $root.'/packages/blocks', 'Flex\\Blocks\\'),
                new BlockPackageSource(
                    ModuleManifest::make('examples/studio-pickup-demo')->title('Pickup Demo')->components([PickupDefinition::class]),
                    $root.'/examples/studio-pickup-demo',
                    'Examples\\PickupDemo\\Blocks\\',
                ),
            ],
            themes: [$themeDir],
            projects: [],
            allowedRoots: [$root.'/packages/blocks', $root.'/examples/studio-pickup-demo', $themeDir],
            cacheFile: $cacheFile,
            bladeCacheDir: $bladeDir,
            publicAssetsDir: $assetsDir,
            themeply: $themeply,
        ));

        self::assertFileExists($cacheFile);
        self::assertCount(17, $compiled->blocks);

        // Reload cold registry strictly from cache file (no source scanning)
        $reloaded = BlockRegistry::fromCacheFile(
            $cacheFile,
            [
                'pkg:flexcms/blocks' => $root.'/packages/blocks',
                'pkg:examples/studio-pickup-demo' => $root.'/examples/studio-pickup-demo',
                'theme:base' => $themeDir,
            ],
            $bladeDir,
            $assetsDir,
        );

        $scope = new ExecutionContext(
            installationId: 'i1',
            tenantId: 't1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('t1', 'site', 'site-j04'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('0', 64),
            appId: ExecutionContext::defaultAppIdForInstallation('i1'),
        );

        $cards = [];
        for ($i = 1; $i <= 24; $i++) {
            $card = new stdClass;
            $card->id = "pt-{$i}";
            $card->title = "Пункт {$i}";
            $card->address = "Улица Тестовая, {$i}";
            $cards[] = $card;
        }
        $pickupView = new stdClass;
        $pickupView->label = 'Пункты выдачи';
        $pickupView->emptyText = 'Пусто';
        $pickupView->items = $cards;

        $articleView = new stdClass;
        $articleView->heading = 'Доставка заказов';
        $articleView->text = 'Быстрая выдача в 24 точках города.';
        $articleView->image = null;

        $presentation = new PagePresentation(
            pageId: 'delivery-24',
            theme: 'base',
            blocks: [
                new BlockPresentation('intro-1', 'core.text-media', 'default', 'main', $articleView),
                new BlockPresentation('cards-1', 'studio.pickup-points', 'compact', 'main', $pickupView),
            ],
            registry: $reloaded,
        );

        $renderer = new RenderPage;
        // Cold + warm renders
        $cold = $renderer->handle($scope, $presentation, RenderMode::Public);
        $warm = $renderer->handle($scope, $presentation, RenderMode::Public);

        foreach ([$cold, $warm] as $page) {
            self::assertSame(0, $page->catalogScans, 'Runtime render must perform 0 catalog/FS scans.');
            self::assertSame([], $page->assets->scripts, 'Public content page must ship 0 JS assets.');
            self::assertStringNotContainsString('<script', strtolower($page->html));
            self::assertStringNotContainsString('data-flex-ref=', $page->html, 'Preview markers must not appear in Public HTML.');
            self::assertStringContainsString('Доставка заказов', $page->html);
            self::assertStringContainsString('Пункт 24', $page->html);
        }
    }

    /** @return array<string, mixed> */
    private function createThemeply(string $dir): array
    {
        $dist = $dir.'/dist';
        mkdir($dist, 0755, true);
        $css = "*,*::before,*::after{box-sizing:border-box}\n";
        file_put_contents($dist.'/reset.css', $css);
        file_put_contents($dir.'/package.json', json_encode([
            'name' => '@themeply/j04',
            'exports' => ['./reset.css' => './dist/reset.css'],
        ], JSON_THROW_ON_ERROR));

        return [
            'commit' => str_repeat('a', 40),
            'lock' => str_repeat('b', 64),
            'export' => './reset.css',
            'sourceSha256' => hash('sha256', $css),
            'packageJsonPath' => $dir.'/package.json',
            'distDir' => $dist,
            'variants' => ['cms' => '#0f4c81', 'studio' => '#0f4c81', 'store' => '#0f4c81'],
        ];
    }

    private function createTheme(string $dir): string
    {
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/theme.json', json_encode([
            'key' => 'base',
            'parent' => null,
            'defaults' => [],
            'tokens' => ['--site-paper' => '#ffffff'],
        ], JSON_THROW_ON_ERROR));

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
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
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
