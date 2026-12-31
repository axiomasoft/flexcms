<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use DomainException;
use Flex\Blocks\BlocksModule;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockPackageSource;
use Flex\Render\Data\BlockPresentation;
use Flex\Render\Data\PagePresentation;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\RenderMode;
use Flex\Render\RenderPage;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tenant\Enums\IsolationMode;

final class RenderPagePerformanceAndTamperTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/flexcms-render-perf-'.bin2hex(random_bytes(5));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_repeated_blocks_render_with_zero_scans_and_tamper_between_requests_is_rejected(): void
    {
        $root = dirname(__DIR__, 3);
        $themeDir = $this->tempDir.'/theme-base';
        mkdir($themeDir, 0700, true);
        file_put_contents($themeDir.'/theme.json', json_encode([
            'key' => 'base',
            'parent' => null,
            'defaults' => [],
            'tokens' => ['--site-paper' => '#ffffff'],
        ], JSON_THROW_ON_ERROR));

        $themeplyDir = $this->tempDir.'/themeply';
        mkdir($themeplyDir.'/dist', 0700, true);
        $css = "*,*::before,*::after{box-sizing:border-box}\n";
        file_put_contents($themeplyDir.'/dist/reset.css', $css);
        file_put_contents($themeplyDir.'/package.json', json_encode([
            'name' => '@themeply/perf',
            'exports' => ['./reset.css' => './dist/reset.css'],
        ], JSON_THROW_ON_ERROR));

        $registry = (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 'perf-r1',
            baseRelease: 'perf-r1',
            profile: 'cms',
            sources: [
                new BlockPackageSource((new BlocksModule)->manifest(), $root.'/packages/blocks', 'Flex\\Blocks\\'),
            ],
            themes: [$themeDir],
            projects: [],
            allowedRoots: [$root.'/packages/blocks', $themeDir],
            cacheFile: $this->tempDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $this->tempDir.'/storage/framework/views',
            publicAssetsDir: $this->tempDir.'/public/assets',
            themeply: [
                'commit' => str_repeat('a', 40),
                'lock' => str_repeat('b', 64),
                'export' => './reset.css',
                'sourceSha256' => hash('sha256', $css),
                'packageJsonPath' => $themeplyDir.'/package.json',
                'distDir' => $themeplyDir.'/dist',
                'variants' => ['cms' => '#0f4c81'],
            ],
        ));

        $blocks = [];
        for ($i = 1; $i <= 20; $i++) {
            $view = new stdClass;
            $view->heading = "Heading {$i}";
            $view->text = "Body {$i}";
            $view->image = null;
            $blocks[] = new BlockPresentation("tm-{$i}", 'core.text-media', 'default', 'main', $view);
        }

        $presentation = new PagePresentation('page-20', 'base', $blocks, $registry);
        $scope = new ExecutionContext(
            installationId: 'i1',
            tenantId: 't1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('t1', 'site', 'site-perf'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('0', 64),
            appId: ExecutionContext::defaultAppIdForInstallation('i1'),
        );

        $renderer = new RenderPage;
        $rendered = $renderer->handle($scope, $presentation, RenderMode::Public);

        self::assertSame(0, $rendered->catalogScans);
        self::assertStringContainsString('Heading 1', $rendered->html);
        self::assertStringContainsString('Heading 20', $rendered->html);

        // Tamper with the compiled PHP views on disk between two RenderPage::handle() calls.
        foreach (array_keys($registry->compiledViews[RenderMode::Public->value]) as $compiledKey) {
            $compiledPath = $registry->compiledViewFile(RenderMode::Public, $compiledKey);
            $original = (string) file_get_contents($compiledPath);
            file_put_contents($compiledPath, $original.'<!--tampered-->');
        }

        try {
            $renderer->handle($scope, $presentation, RenderMode::Public);
            self::fail('Expected compiled_view_mismatch after on-disk tampering.');
        } catch (DomainException $e) {
            self::assertStringContainsString('compiled_view_mismatch', $e->getMessage());
        }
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
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
