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
use Flex\Render\Data\BlockRegistry;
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

        // Reload registry without reading source/asset/view artifacts and verify public render reads only rendered views.
        $textMediaCompiledPath = '';
        foreach ($registry->compiledViews[RenderMode::Public->value] as $key => $meta) {
            if (str_contains($key, 'TextMedia')) {
                $textMediaCompiledPath = $registry->compiledViewFile(RenderMode::Public, $key);
                break;
            }
        }
        self::assertNotSame('', $textMediaCompiledPath);

        $cacheFile = $this->tempDir.'/bootstrap/cache/flex-blocks.php';
        $bladeDir = $this->tempDir.'/storage/framework/views';
        $assetsDir = $this->tempDir.'/public/assets';
        $rootMap = ['pkg:flexcms/blocks' => $root.'/packages/blocks', 'theme:base' => $themeDir];

        // Remove manifest, assets, all preview views, and every other public compiled view.
        $this->removeDirectory($assetsDir);
        $this->removeDirectory($bladeDir.'/perf-r1/preview');
        $publicViews = glob($bladeDir.'/perf-r1/public/*.php');
        foreach ($publicViews !== false ? $publicViews : [] as $compiledFile) {
            if (realpath($compiledFile) !== realpath($textMediaCompiledPath)) {
                @unlink($compiledFile);
            }
        }

        // Runtime load succeeds on checksum alone and public render reads no file outside the rendered view.
        $runtimeRegistry = BlockRegistry::fromCacheFile($cacheFile, $rootMap, $bladeDir, $assetsDir);
        $runtimeRendered = $renderer->handle(
            $scope,
            new PagePresentation('page-20-cold', 'base', $blocks, $runtimeRegistry),
            RenderMode::Public,
        );
        self::assertSame(0, $runtimeRendered->catalogScans);
        self::assertStringContainsString('Heading 1', $runtimeRendered->html);

        // Full artifact verification rejects missing manifest/assets/views.
        try {
            BlockRegistry::fromCacheFile($cacheFile, $rootMap, $bladeDir, $assetsDir, verifyArtifacts: true);
            self::fail('Expected full verification to reject deleted release artifacts.');
        } catch (DomainException $e) {
            self::assertStringContainsString('release_manifest_missing', $e->getMessage());
        }

        // Tampering with the registry cache file itself is rejected immediately on runtime load.
        $originalCache = (string) file_get_contents($cacheFile);
        file_put_contents($cacheFile, str_replace("'perf-r1'", "'tampered-r1'", $originalCache));
        try {
            BlockRegistry::fromCacheFile($cacheFile, $rootMap, $bladeDir, $assetsDir);
            self::fail('Expected registry_checksum_mismatch after editing registry cache file.');
        } catch (DomainException $e) {
            self::assertSame('registry_checksum_mismatch', $e->getMessage());
        }
        file_put_contents($cacheFile, $originalCache);

        // Recompile a clean release to test preview tamper check and public verifyIntegrity() tamper check.
        $cleanDir = $this->tempDir.'/clean';
        $cleanRegistry = (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 'perf-r2',
            baseRelease: 'perf-r2',
            profile: 'cms',
            sources: [
                new BlockPackageSource((new BlocksModule)->manifest(), $root.'/packages/blocks', 'Flex\\Blocks\\'),
            ],
            themes: [$themeDir],
            projects: [],
            allowedRoots: [$root.'/packages/blocks', $themeDir],
            cacheFile: $cleanDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $cleanDir.'/storage/framework/views',
            publicAssetsDir: $cleanDir.'/public/assets',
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

        foreach (array_keys($cleanRegistry->compiledViews[RenderMode::Preview->value]) as $compiledKey) {
            $compiledPath = $cleanRegistry->compiledViewFile(RenderMode::Preview, $compiledKey);
            file_put_contents($compiledPath, file_get_contents($compiledPath).'<!--tampered-->');
        }
        try {
            $renderer->handle(
                $scope,
                new PagePresentation('page-20-preview', 'base', $blocks, $cleanRegistry),
                RenderMode::Preview,
            );
            self::fail('Expected compiled_view_mismatch in preview mode after on-disk tampering.');
        } catch (DomainException $e) {
            self::assertStringContainsString('compiled_view_mismatch', $e->getMessage());
        }

        try {
            $cleanRegistry->verifyIntegrity();
            self::fail('Expected verifyIntegrity() to reject tampered preview compiled view.');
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
