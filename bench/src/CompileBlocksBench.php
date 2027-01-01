<?php

declare(strict_types=1);

namespace Flex\Bench;

use Examples\PickupDemo\Blocks\PickupPoints\Definition as PickupDefinition;
use FilesystemIterator;
use Flex\Blocks\BlocksModule;
use Flex\Blocks\TextMedia\Definition as TextMediaDefinition;
use Flex\Render\BlockCompilePolicy;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockPackageSource;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\Data\ThemeplyOptions;
use Flex\Render\Enums\BlockProfile;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
final class CompileBlocksBench
{
    private string $repoRoot = '';

    private string $tempDir = '';

    private ?CompileBlocks $compiler = null;

    private ?BlockRegistry $registry = null;

    private int $sequence = 0;

    private ?ThemeplyOptions $themeply = null;

    /** @var list<BlockPackageSource> */
    private array $sources = [];

    public function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 2);
        if (! class_exists(TextMediaDefinition::class)) {
            require_once $this->repoRoot.'/packages/blocks/blocks/TextMedia/Definition.php';
        }
        if (! class_exists(PickupDefinition::class)) {
            require_once $this->repoRoot.'/examples/studio-pickup-demo/blocks/PickupPoints/Definition.php';
        }

        $this->tempDir = sys_get_temp_dir().'/flexcms-bench-compile-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/config/platform/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/config/platform/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        $this->themeply = new ThemeplyOptions(
            path: $themeplyDir,
            export: './reset.css',
            sourceSha256: $themeJson['sha256'],
            commit: $workspaceJson['themeon']['commit'],
            lock: $themeJson['lock'],
            variants: $themeJson['variants'],
        );

        $this->sources = [
            new BlockPackageSource(
                (new BlocksModule)->manifest(),
                $this->repoRoot.'/packages/blocks',
                'Flex\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('examples/studio-pickup-demo')->title('Studio Pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/examples/studio-pickup-demo',
                'Examples\\PickupDemo\\Blocks\\',
            ),
        ];

        $this->compiler = new CompileBlocks(
            policy: new BlockCompilePolicy(['App\\']),
        );
    }

    public function tearDown(): void
    {
        if ($this->tempDir === '' || ! is_dir($this->tempDir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($this->tempDir);
    }

    #[Revs(2)]
    #[Iterations(3)]
    #[AfterMethods('checkRegistry')]
    public function benchCompileStudioBlocks(): void
    {
        $this->sequence++;
        $releaseId = 'bench-compile-'.$this->sequence;
        $outDir = $this->tempDir.'/'.$releaseId;

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: BlockProfile::Cms,
            sources: $this->sources,
            themes: [$this->repoRoot.'/examples/studio-pickup-demo/themes/agency', $this->repoRoot.'/examples/studio-pickup-demo/themes/showcase'],
            allowedRoots: [
                $this->repoRoot.'/packages/blocks',
                $this->repoRoot.'/examples/studio-pickup-demo',
                $this->repoRoot.'/examples/studio-pickup-demo/themes',
            ],
            cacheFile: $outDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir.'/storage/framework/views',
            publicAssetsDir: $outDir.'/public/assets',
            themeply: $this->themeply ?? throw new \LogicException('Benchmark not initialized.'),
            studio: ['s1' => $this->repoRoot.'/examples/studio-pickup-demo/studio/s1'],
        );

        $this->registry = $this->compiler()->handle($inputs);
    }

    public function checkRegistry(): void
    {
        $registry = $this->registry;
        if (! $registry instanceof BlockRegistry || $registry->releaseId !== 'bench-compile-'.$this->sequence
            || ! isset($registry->blocks['core.text-media'], $registry->blocks['studio.pickup-points'], $registry->themes['agency'], $registry->projects['s1'])
            || ($registry->compiledViews['public'] ?? []) === [] || ($registry->compiledViews['preview'] ?? []) === []) {
            throw new UnexpectedValueException('Expected compiled public and preview views for the studio release.');
        }
    }

    private function compiler(): CompileBlocks
    {
        return $this->compiler ?? throw new \LogicException('Benchmark not initialized.');
    }
}
