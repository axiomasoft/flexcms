<?php

declare(strict_types=1);

namespace Tests\Feature\Blocks;

use Flex\Blocks\BlocksModule;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockPackageSource;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\Enums\BlockProfile;
use PHPUnit\Framework\TestCase;
use Tests\Support\ThemeplyFixture;

final class BlocksCatalogTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/flexcms-blocks-catalog-'.bin2hex(random_bytes(5));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_packages_blocks_exports_exactly_16_blocks_and_compiles_cleanly(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertDirectoryDoesNotExist($root.'/packages/content/blocks', 'packages/content must not hold block templates.');
        self::assertDirectoryExists($root.'/packages/blocks/blocks');

        $manifest = (new BlocksModule)->manifest();
        self::assertSame('flexcms/blocks', $manifest->composerName);
        self::assertCount(16, $manifest->components, 'Expected exactly 16 base blocks in packages/blocks.');

        $expectedNames = [
            'Breadcrumbs',
            'CtaBanner',
            'Divider',
            'FaqAccordion',
            'FeatureGrid',
            'Gallery',
            'Group',
            'Heading',
            'Hero',
            'Image',
            'Link',
            'RichText',
            'Stats',
            'Testimonial',
            'Text',
            'TextMedia',
        ];

        $expectedDefinitions = [];
        foreach ($expectedNames as $name) {
            $blockDir = $root.'/packages/blocks/blocks/'.$name;
            self::assertDirectoryExists($blockDir);
            self::assertFileExists($blockDir.'/Definition.php');
            self::assertFileExists($blockDir.'/views/default.blade.php');
            self::assertFileExists($blockDir.'/assets/default.css');
            self::assertFileExists($blockDir.'/lang/ru.php');
            $definition = 'Flex\\Blocks\\'.$name.'\\Definition';
            $expectedDefinitions[] = $definition;
            $describe = [$definition, 'describe'];
            self::assertIsCallable($describe, $name);
            $descriptor = $describe();
            self::assertIsArray($descriptor);
            self::assertIsString($descriptor['key'] ?? null);
            foreach (['schemaVersion', 'viewContract'] as $version) {
                self::assertIsInt($descriptor[$version] ?? null);
                self::assertGreaterThanOrEqual(1, $descriptor[$version]);
            }
            $lang = require $blockDir.'/lang/ru.php';
            self::assertIsArray($lang);
            self::assertNotEmpty($lang['title'] ?? null, $name);
        }
        self::assertSame($expectedDefinitions, $manifest->components);

        // Compile all 16 blocks into bootstrap/cache/flex-blocks.php via CompileBlocks
        $themeDir = $this->createMinimalTheme($this->tempDir.'/theme-base');
        $themeply = ThemeplyFixture::create($this->tempDir.'/themeply');
        $cacheFile = $this->tempDir.'/bootstrap/cache/flex-blocks.php';

        $registry = (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 'catalog-blocks',
            baseRelease: 'catalog-blocks',
            profile: BlockProfile::Cms,
            sources: [
                new BlockPackageSource($manifest, $root.'/packages/blocks', 'Flex\\Blocks\\'),
            ],
            themes: [$themeDir],
            allowedRoots: [$root.'/packages/blocks', $themeDir],
            cacheFile: $cacheFile,
            bladeCacheDir: $this->tempDir.'/storage/framework/views',
            publicAssetsDir: $this->tempDir.'/public/assets',
            themeply: $themeply,
        ));

        self::assertFileExists($cacheFile);
        self::assertCount(16, $registry->blocks);
        $registry->verifyIntegrity();
    }

    private function createMinimalTheme(string $dir): string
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
