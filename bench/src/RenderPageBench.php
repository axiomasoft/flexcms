<?php

declare(strict_types=1);

namespace Flex\Bench;

use Examples\PickupDemo\Blocks\PickupPoints\Definition as PickupDefinition;
use FilesystemIterator;
use Flex\Blocks\BlocksModule;
use Flex\Blocks\TextMedia\Definition as TextMediaDefinition;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Render\BlockCompilePolicy;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockPackageSource;
use Flex\Render\Data\BlockPresentation;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\PagePresentation;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\Data\RenderedPage;
use Flex\Render\Data\SelectedViews;
use Flex\Render\Data\ThemeplyOptions;
use Flex\Render\Enums\BlockProfile;
use Flex\Render\RenderMode;
use Flex\Render\RenderPage;
use Flex\Render\ResolveVariant;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tenant\Enums\IsolationMode;
use UnexpectedValueException;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
final class RenderPageBench
{
    private string $tempDir = '';

    private ?RenderPage $renderPage = null;

    private ?ResolveVariant $resolveVariant = null;

    private ?ExecutionContext $scope = null;

    private ?PagePresentation $presentation = null;

    private ?RenderedPage $rendered = null;

    /** @var array{layer: string, variant: string, view: string, fallback: bool}|null */
    private ?array $variant = null;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $variantLayers = [];

    /** @var array<string, bool> */
    private array $allowFallback = [];

    public function setUp(): void
    {
        $repoRoot = dirname(__DIR__, 2);
        $this->loadBlockDefinitions($repoRoot);

        $this->tempDir = sys_get_temp_dir().'/flexcms-bench-render-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);

        $registry = $this->compileStudioRegistry($repoRoot, $this->tempDir, 'bench-render-1');

        $this->renderPage = new RenderPage;
        $this->resolveVariant = new ResolveVariant;
        $this->scope = new ExecutionContext(
            installationId: 'i1',
            tenantId: 't1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('t1', 'site', 's1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('0', 64),
            appId: ExecutionContext::defaultAppIdForInstallation('i1'),
        );

        $points = [
            (object) [
                'id' => 'pt-1',
                'title' => 'Центральный пункт',
                'address' => 'ул. Ленина, 10',
                'district' => 'Центральный',
            ],
            (object) [
                'id' => 'pt-2',
                'title' => 'Северный пункт',
                'address' => 'пр. Мира, 42',
                'district' => 'Северный',
            ],
        ];

        $this->presentation = new PagePresentation(
            pageId: 'home',
            theme: 'agency',
            blocks: [
                new BlockPresentation(
                    instanceId: 'hero-1',
                    blockKey: 'core.text-media',
                    variant: 'default',
                    slot: 'main',
                    viewData: (object) [
                        'heading' => 'Добро пожаловать в FlexCMS',
                        'text' => 'Быстрая и безопасная публикация контента с precompiled Blade.',
                        'image' => (object) [
                            'src' => '/media/hero.webp',
                            'alt' => 'Иллюстрация',
                            'width' => 1200,
                            'height' => 630,
                        ],
                    ],
                ),
                new BlockPresentation(
                    instanceId: 'pickup-1',
                    blockKey: 'studio.pickup-points',
                    variant: 'default',
                    slot: 'main',
                    viewData: (object) [
                        'label' => 'Пункты выдачи',
                        'items' => $points,
                        'emptyText' => 'Пунктов пока нет',
                    ],
                ),
            ],
            registry: $registry,
        );

        $this->variantLayers = [
            'project' => [],
            'theme' => [
                'default' => ['viewContract' => 1, 'assetsReady' => true, 'path' => 'examples/studio-pickup-demo/themes/agency/blocks/studio.pickup-points/default.blade.php'],
            ],
            'parent' => [],
            'package' => [
                'default' => ['viewContract' => 1, 'assetsReady' => true, 'path' => 'examples/studio-pickup-demo/blocks/PickupPoints/views/default.blade.php'],
            ],
        ];
        $this->allowFallback = [
            'default' => false,
            'compact' => true,
        ];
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

    #[Revs(20)]
    #[Iterations(5)]
    #[AfterMethods('checkPublicPage')]
    public function benchRenderPublicPage(): void
    {
        $this->rendered = $this->renderPage()->handle($this->scope(), $this->presentation(), RenderMode::Public);
    }

    public function checkPublicPage(): void
    {
        $page = $this->checkRenderedPage(RenderMode::Public);
        if ($page->trace !== [] || $page->sourceMap !== [] || $page->selectedViews instanceof SelectedViews || $page->assets->scripts !== []) {
            throw new UnexpectedValueException('Expected public output without preview metadata or scripts.');
        }
    }

    #[Revs(20)]
    #[Iterations(5)]
    #[AfterMethods('checkPreviewPage')]
    public function benchRenderPreviewPage(): void
    {
        $this->rendered = $this->renderPage()->handle($this->scope(), $this->presentation(), RenderMode::Preview);
    }

    public function checkPreviewPage(): void
    {
        $page = $this->checkRenderedPage(RenderMode::Preview);
        if (count($page->trace) !== 2 || array_column($page->sourceMap, 'instanceId') !== ['hero-1', 'pickup-1']) {
            throw new UnexpectedValueException('Expected preview metadata for both blocks.');
        }
    }

    private function checkRenderedPage(RenderMode $mode): RenderedPage
    {
        $page = $this->rendered;
        if (! $page instanceof RenderedPage || $page->mode !== $mode || $page->catalogScans !== 0
            || ! str_contains($page->html, 'Добро пожаловать в FlexCMS')
            || ! str_contains($page->html, 'Северный пункт')) {
            throw new UnexpectedValueException('Expected both rendered blocks with no catalog scans.');
        }

        return $page;
    }

    #[Revs(500)]
    #[Iterations(5)]
    #[AfterMethods('checkFallback')]
    public function benchResolveVariantFallback(): void
    {
        $this->variant = $this->resolveVariant()->handle($this->variantLayers, $this->allowFallback, 1, 'compact');
    }

    public function checkFallback(): void
    {
        if ($this->variant === null || ! $this->variant['fallback']
            || $this->variant['variant'] !== 'default' || $this->variant['layer'] !== 'theme') {
            throw new UnexpectedValueException('Expected the missing compact variant to fall back to the theme default.');
        }
    }

    private function loadBlockDefinitions(string $repoRoot): void
    {
        if (! class_exists(TextMediaDefinition::class)) {
            require_once $repoRoot.'/packages/blocks/blocks/TextMedia/Definition.php';
        }
        if (! class_exists(PickupDefinition::class)) {
            require_once $repoRoot.'/examples/studio-pickup-demo/blocks/PickupPoints/Definition.php';
        }
    }

    private function compileStudioRegistry(string $repoRoot, string $outDir, string $releaseId): BlockRegistry
    {
        $themeJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $repoRoot.'/tests/Fixtures/themeply/packages/css';

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: BlockProfile::Cms,
            sources: [
                new BlockPackageSource(
                    (new BlocksModule)->manifest(),
                    $repoRoot.'/packages/blocks',
                    'Flex\\Blocks\\',
                ),
                new BlockPackageSource(
                    ModuleManifest::make('examples/studio-pickup-demo')->title('Studio Pickup')->components([PickupDefinition::class]),
                    $repoRoot.'/examples/studio-pickup-demo',
                    'Examples\\PickupDemo\\Blocks\\',
                ),
            ],
            themes: [$repoRoot.'/examples/studio-pickup-demo/themes/agency', $repoRoot.'/examples/studio-pickup-demo/themes/showcase'],
            allowedRoots: [
                $repoRoot.'/packages/blocks',
                $repoRoot.'/examples/studio-pickup-demo',
                $repoRoot.'/examples/studio-pickup-demo/themes',
            ],
            cacheFile: $outDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir.'/storage/framework/views',
            publicAssetsDir: $outDir.'/public/assets',
            themeply: new ThemeplyOptions(
                path: $themeplyDir,
                export: './reset.css',
                sourceSha256: $themeJson['sha256'],
                commit: $workspaceJson['themeon']['commit'],
                lock: $themeJson['lock'],
                variants: $themeJson['variants'],
            ),
            studio: ['s1' => $repoRoot.'/examples/studio-pickup-demo/studio/s1'],
        );

        $policy = new BlockCompilePolicy(['App\\']);

        return (new CompileBlocks(policy: $policy))->handle($inputs);
    }

    private function renderPage(): RenderPage
    {
        return $this->renderPage ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function resolveVariant(): ResolveVariant
    {
        return $this->resolveVariant ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function presentation(): PagePresentation
    {
        return $this->presentation ?? throw new \LogicException('Benchmark not initialized.');
    }
}
