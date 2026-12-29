<?php

declare(strict_types=1);

namespace FlexCMS\Bench;

use Examples\PickupDemo\Blocks\PickupPoints\Definition as PickupDefinition;
use FilesystemIterator;
use FlexCMS\Blocks\BlocksModule;
use FlexCMS\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Render\BlockCompilePolicy;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\ReleaseInputs;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
final class CompileBlocksBench
{
    private string $repoRoot = '';

    private string $tempDir = '';

    private ?CompileBlocks $compiler = null;

    private int $sequence = 0;

    /** @var array<string, mixed> */
    private array $themeply = [];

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

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        $this->themeply = [
            'commit' => $workspaceJson['themeon']['commit'],
            'lock' => $themeJson['lock'],
            'export' => './reset.css',
            'sourceSha256' => $themeJson['sha256'],
            'packageJsonPath' => $themeplyDir.'/package.json',
            'distDir' => $themeplyDir.'/dist',
            'variants' => $themeJson['variants'],
        ];

        $this->sources = [
            new BlockPackageSource(
                (new BlocksModule)->manifest(),
                $this->repoRoot.'/packages/blocks',
                'FlexCMS\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('examples/studio-pickup-demo')->title('Studio Pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/examples/studio-pickup-demo',
                'Examples\\PickupDemo\\Blocks\\',
            ),
        ];

        $this->compiler = new CompileBlocks(
            policy: new BlockCompilePolicy(['Commerz\\', 'FlexStore\\Storefront\\']),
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
    public function benchCompileStudioBlocks(): void
    {
        $this->sequence++;
        $releaseId = 'bench-compile-'.$this->sequence;
        $outDir = $this->tempDir.'/'.$releaseId;

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: 'studio',
            sources: $this->sources,
            themes: [$this->repoRoot.'/themes/agency', $this->repoRoot.'/themes/showcase'],
            projects: ['s1' => $this->repoRoot.'/projects/s1'],
            allowedRoots: [
                $this->repoRoot.'/packages/blocks',
                $this->repoRoot.'/examples/studio-pickup-demo',
                $this->repoRoot.'/themes',
                $this->repoRoot.'/projects',
            ],
            cacheFile: $outDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir.'/storage/framework/views',
            publicAssetsDir: $outDir.'/public/assets',
            themeply: $this->themeply,
        );

        $this->compiler()->handle($inputs);
    }

    private function compiler(): CompileBlocks
    {
        return $this->compiler ?? throw new \LogicException('Benchmark not initialized.');
    }
}
