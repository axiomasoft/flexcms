<?php

declare(strict_types=1);

namespace Tests\Feature\Render;

use DomainException;
use FlexCMS\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\OverrideDescriptor;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Data\ViewContract;
use FlexCMS\Render\ResolveVariant;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Render\Themes\CheckOverride;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResolveVariant15CasesTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/flexcms-j04-15cases-'.bin2hex(random_bytes(5));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    /**
     * 15 parametrized combinations of studio -> theme -> parent -> package and default vs compact.
     *
     * @param  array<string, array<string, array{viewContract: int, assetsReady: bool, path: string}>>  $layers
     * @param  array<string, bool>  $allowFallback
     */
    #[DataProvider('cascade15Cases')]
    public function test_resolve_variant_15_cases_matrix(
        array $layers,
        array $allowFallback,
        ?string $requested,
        string $expectedLayer,
        string $expectedVariant,
        bool $expectedFallback,
        string $expectedView,
    ): void {
        $result = (new ResolveVariant)->handle($layers, $allowFallback, 1, $requested);

        self::assertSame($expectedLayer, $result['layer']);
        self::assertSame($expectedVariant, $result['variant']);
        self::assertSame($expectedFallback, $result['fallback']);
        self::assertSame($expectedView, $result['view']);
    }

    /**
     * @return iterable<string, array{
     *     array<string, array<string, array{viewContract: int, assetsReady: bool, path: string}>>,
     *     array<string, bool>,
     *     ?string,
     *     string,
     *     string,
     *     bool,
     *     string
     * }>
     */
    public static function cascade15Cases(): iterable
    {
        $v = static fn (string $path): array => ['viewContract' => 1, 'assetsReady' => true, 'path' => $path];
        $fb = ['default' => false, 'compact' => true];
        $noFb = ['default' => false, 'compact' => false];

        yield '01_studio_default_wins_all' => [
            ['studio' => ['default' => $v('s.def')], 'theme' => ['default' => $v('t.def')], 'parent' => ['default' => $v('pt.def')], 'package' => ['default' => $v('p.def')]],
            $fb, 'default', 'studio', 'default', false, 's.def',
        ];
        yield '02_theme_default_wins_over_parent_pkg' => [
            ['theme' => ['default' => $v('t.def')], 'parent' => ['default' => $v('pt.def')], 'package' => ['default' => $v('p.def')]],
            $fb, 'default', 'theme', 'default', false, 't.def',
        ];
        yield '03_parent_default_wins_over_pkg' => [
            ['parent' => ['default' => $v('pt.def')], 'package' => ['default' => $v('p.def')]],
            $fb, 'default', 'parent', 'default', false, 'pt.def',
        ];
        yield '04_package_default_baseline' => [
            ['package' => ['default' => $v('p.def')]],
            $fb, 'default', 'package', 'default', false, 'p.def',
        ];
        yield '05_null_requested_resolves_default' => [
            ['studio' => ['default' => $v('s.def')], 'package' => ['default' => $v('p.def')]],
            $fb, null, 'studio', 'default', false, 's.def',
        ];
        yield '06_studio_compact_wins_all' => [
            ['studio' => ['compact' => $v('s.cmp')], 'theme' => ['compact' => $v('t.cmp')], 'parent' => ['compact' => $v('pt.cmp')], 'package' => ['compact' => $v('p.cmp')]],
            $fb, 'compact', 'studio', 'compact', false, 's.cmp',
        ];
        yield '07_theme_compact_wins_over_parent_pkg' => [
            ['theme' => ['compact' => $v('t.cmp')], 'parent' => ['compact' => $v('pt.cmp')], 'package' => ['compact' => $v('p.cmp')]],
            $fb, 'compact', 'theme', 'compact', false, 't.cmp',
        ];
        yield '08_parent_compact_wins_over_pkg' => [
            ['parent' => ['compact' => $v('pt.cmp')], 'package' => ['compact' => $v('p.cmp')]],
            $fb, 'compact', 'parent', 'compact', false, 'pt.cmp',
        ];
        yield '09_package_compact_baseline' => [
            ['package' => ['compact' => $v('p.cmp'), 'default' => $v('p.def')]],
            $fb, 'compact', 'package', 'compact', false, 'p.cmp',
        ];
        yield '10_exact_pkg_compact_beats_studio_default' => [
            ['studio' => ['default' => $v('s.def')], 'package' => ['compact' => $v('p.cmp'), 'default' => $v('p.def')]],
            $fb, 'compact', 'package', 'compact', false, 'p.cmp',
        ];
        yield '11_exact_theme_compact_beats_studio_default' => [
            ['studio' => ['default' => $v('s.def')], 'theme' => ['compact' => $v('t.cmp')], 'package' => ['default' => $v('p.def')]],
            $fb, 'compact', 'theme', 'compact', false, 't.cmp',
        ];
        yield '12_exact_parent_compact_beats_studio_theme_default' => [
            ['studio' => ['default' => $v('s.def')], 'theme' => ['default' => $v('t.def')], 'parent' => ['compact' => $v('pt.cmp')], 'package' => ['default' => $v('p.def')]],
            $fb, 'compact', 'parent', 'compact', false, 'pt.cmp',
        ];
        yield '13_fallback_compact_to_studio_default' => [
            ['studio' => ['default' => $v('s.def')], 'package' => ['default' => $v('p.def')]],
            $fb, 'compact', 'studio', 'default', true, 's.def',
        ];
        yield '14_fallback_compact_to_theme_default' => [
            ['theme' => ['default' => $v('t.def')], 'package' => ['default' => $v('p.def')]],
            $fb, 'compact', 'theme', 'default', true, 't.def',
        ];
        yield '15_no_fallback_exact_parent_compact_still_matches' => [
            ['parent' => ['compact' => $v('pt.cmp')], 'package' => ['default' => $v('p.def')]],
            $noFb, 'compact', 'parent', 'compact', false, 'pt.cmp',
        ];
    }

    public function test_theme_cycle_rejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cycle');

        BuildLayers::resolveSingleParent('theme-a', [
            'theme-a' => ['parent' => 'theme-b'],
            'theme-b' => ['parent' => 'theme-a'],
        ]);
    }

    public function test_missing_slot_and_stale_base_digest_rejected_before_release_switch(): void
    {
        $baseSource = '<section><h2>{{ $view->heading }}</h2><p>{{ $view->text }}</p></section>';
        $baseHash = hash('sha256', $baseSource);

        $missingSlot = (new CheckOverride)->handle(
            new OverrideDescriptor(
                block: 'core.text-media',
                variant: 'default',
                owner: 'studio',
                baseRelease: 'r1',
                basePath: 'blocks/TextMedia/views/default.blade.php',
                baseHash: $baseHash,
                viewContract: 1,
                assets: 'inherit',
                overridePath: 'studio/s1/blocks/core.text-media/default.blade.php',
                templateSource: '<section><p>no heading slot</p></section>',
                sourceHash: hash('sha256', '<section><p>no heading slot</p></section>'),
            ),
            new ViewContract(
                block: 'core.text-media',
                variant: 'default',
                version: 1,
                requiredSlots: ['heading', 'text'],
                currentBaseHash: $baseHash,
                currentBaseSource: $baseSource,
                previousBaseHash: $baseHash,
                previousBaseSource: $baseSource,
            ),
        );
        self::assertFalse($missingSlot->compatible);
        self::assertSame('view_contract_mismatch', $missingSlot->status);

        // Compile r2 with stale baseDigest in studio/s1/blocks/core.text-media/override.json -> CompileBlocks must abort!
        $root = dirname(__DIR__, 3);
        $themeply = $this->createThemeply($this->tempDir.'/themeply');
        $theme = $this->createTheme($this->tempDir.'/theme-a');
        $studioSite = $this->tempDir.'/studio/s1';
        $overrideDir = $studioSite.'/blocks/core.text-media';
        mkdir($overrideDir, 0755, true);
        file_put_contents($overrideDir.'/default.blade.php', (string) file_get_contents($root.'/packages/blocks/blocks/TextMedia/views/default.blade.php'));
        file_put_contents($overrideDir.'/override.json', json_encode([
            'block' => 'core.text-media',
            'variant' => 'default',
            'owner' => 'studio',
            'baseRelease' => 'r1',
            'basePath' => 'blocks/TextMedia/views/default.blade.php',
            'baseDigest' => str_repeat('0', 64),
            'contractVersion' => 1,
            'assets' => 'inherit',
        ], JSON_THROW_ON_ERROR));

        $cacheFile = $this->tempDir.'/cache/flex-blocks-stale.php';
        $caught = null;
        try {
            (new CompileBlocks)->handle(new ReleaseInputs(
                releaseId: 'r-stale',
                baseRelease: 'r1',
                profile: 'studio',
                sources: [new BlockPackageSource(ModuleManifest::make('flexcms/blocks')->components([TextMediaDefinition::class]), $root.'/packages/blocks', 'FlexCMS\\Blocks\\')],
                themes: [$theme],
                projects: [],
                allowedRoots: [$root.'/packages/blocks', $theme, $studioSite],
                cacheFile: $cacheFile,
                bladeCacheDir: $this->tempDir.'/views',
                publicAssetsDir: $this->tempDir.'/assets',
                themeply: $themeply,
                studio: ['s1' => $studioSite],
            ));
        } catch (DomainException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(DomainException::class, $caught);
        self::assertSame('stale_base_digest', $caught->getMessage());
        self::assertFileDoesNotExist($cacheFile, 'Release cache must NOT be written when baseDigest is stale.');
    }

    public function test_old_release_assets_remain_immutable_after_new_release(): void
    {
        $root = dirname(__DIR__, 3);
        $themeply = $this->createThemeply($this->tempDir.'/themeply-assets');
        $theme = $this->createTheme($this->tempDir.'/theme-assets');
        $source = new BlockPackageSource(ModuleManifest::make('flexcms/blocks')->components([TextMediaDefinition::class]), $root.'/packages/blocks', 'FlexCMS\\Blocks\\');

        $assetsDir = $this->tempDir.'/public/assets';
        $bladeDir = $this->tempDir.'/views';

        $r1 = (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 'r1',
            baseRelease: 'r1',
            profile: 'cms',
            sources: [$source],
            themes: [$theme],
            projects: [],
            allowedRoots: [$root.'/packages/blocks', $theme],
            cacheFile: $this->tempDir.'/r1.php',
            bladeCacheDir: $bladeDir,
            publicAssetsDir: $assetsDir,
            themeply: $themeply,
        ));

        $r1ThemeAsset = array_values($r1->assets->themeAssets)[0];
        $r1File = $assetsDir.'/r1/'.$r1ThemeAsset['fileName'];
        $r1Bytes = (string) file_get_contents($r1File);

        $r2 = (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 'r2',
            baseRelease: 'r1',
            profile: 'cms',
            sources: [$source],
            themes: [$theme],
            projects: [],
            allowedRoots: [$root.'/packages/blocks', $theme],
            cacheFile: $this->tempDir.'/r2.php',
            bladeCacheDir: $bladeDir,
            publicAssetsDir: $assetsDir,
            themeply: $themeply,
            previousRegistry: $r1,
            oldAssetsRequired: true,
        ));

        self::assertSame($r1Bytes, (string) file_get_contents($r1File));
        $r1->verifyIntegrity();
        $r2->verifyIntegrity();
    }

    /** @return array<string, mixed> */
    private function createThemeply(string $dir): array
    {
        $dist = $dir.'/dist';
        mkdir($dist, 0755, true);
        $css = "html{margin:0}\n";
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
            'key' => 'agency',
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
