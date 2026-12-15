<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use DomainException;
use FlexCMS\Render\Assets\CollectAssets;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\Data\RenderedPage;
use FlexCMS\Render\Data\SelectedViews;
use FlexCMS\Render\Data\ThemeSelection;
use FlexCMS\Render\Internal\TemplateGuard;
use FlexCMS\Render\Themes\BuildLayers;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

/**
 * Renders pre-resolved PagePresentation using precompiled Blade templates and site-bound layers.
 */
final class RenderPage
{
    public function __construct(
        private readonly BuildLayers $buildLayers = new BuildLayers(),
        private readonly ResolveVariant $resolveVariant = new ResolveVariant(),
        private readonly CollectAssets $collectAssets = new CollectAssets(),
    ) {}

    /**
     * @param SiteContext|object $scope
     */
    public function handle(
        object $scope,
        PagePresentation $presentation,
        RenderMode $mode,
    ): RenderedPage {
        $siteId = SiteContext::siteIdOf($scope);
        $registry = $presentation->registry;
        $layers = $this->buildLayers->handle($scope, new ThemeSelection($presentation->theme), $registry);

        $files = new Filesystem();
        $engine = new PhpEngine($files);
        $viewFactory = $this->createLoopEnv($files, $engine);

        $fragments = [];
        $selectedEntries = [];
        $trace = [];

        foreach ($presentation->blocks as $block) {
            $renderedBlock = $this->renderBlock(
                $block,
                $registry,
                $layers->forBlock($block->blockKey),
                $mode,
                $engine,
                $viewFactory,
            );
            $fragments[] = $renderedBlock['html'];
            $selectedEntries[] = $renderedBlock['selected'];
            if ($mode === RenderMode::Preview) {
                $trace[] = $renderedBlock['trace'];
            }
        }

        $html = implode("\n", $fragments);
        TemplateGuard::assertSingleDomOwnerInHtml($html);

        $selectedViews = new SelectedViews(
            siteId: $siteId,
            theme: $presentation->theme,
            entries: $selectedEntries,
        );
        $assets = $this->collectAssets->handle($registry->assets, $selectedViews);

        return new RenderedPage(
            siteId: $siteId,
            releaseId: $registry->releaseId,
            pageId: $presentation->pageId,
            mode: $mode,
            html: $html,
            assets: $assets,
            selectedViews: $selectedViews,
            trace: $trace,
            catalogScans: 0,
        );
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $blockLayers
     * @return array{html: string, selected: array<string, mixed>, trace: array<string, mixed>}
     */
    private function renderBlock(
        BlockPresentation $block,
        BlockRegistry $registry,
        array $blockLayers,
        RenderMode $mode,
        PhpEngine $engine,
        Factory $viewFactory,
    ): array {
        $spec = $registry->require($block->blockKey);
        $spec->assertSlotAllowed($block->slot);

        $resolved = $this->resolveVariant->handle(
            $blockLayers,
            $spec->allowFallback,
            $spec->viewContract,
            $block->variant,
        );

        $entry = $blockLayers[$resolved['layer']][$resolved['variant']];
        $compiledKey = $entry['rootAlias'] . ':' . $entry['path'];
        $compiledPath = $registry->compiledViewFile($mode, $compiledKey);

        $header = (string) file_get_contents($compiledPath, false, null, 0, 256);
        $expectedHeader = "release={$registry->releaseId} mode={$mode->value} hash={$entry['sourceHash']}";
        if (!str_contains($header, $expectedHeader)) {
            throw new DomainException("compiled_view_mismatch:{$compiledKey}");
        }

        $html = trim($engine->get($compiledPath, ['view' => $block->viewData, '__env' => $viewFactory]));

        return [
            'html' => $html,
            'selected' => [
                'instanceId' => $block->instanceId,
                'blockKey' => $block->blockKey,
                'layer' => $resolved['layer'],
                'variant' => $resolved['variant'],
                'assetKeys' => $entry['assetKeys'],
            ],
            'trace' => [
                'instanceId' => $block->instanceId,
                'blockKey' => $block->blockKey,
                'requestedVariant' => $block->variant,
                'layer' => $resolved['layer'],
                'variant' => $resolved['variant'],
                'view' => $resolved['view'],
                'fallback' => $resolved['fallback'],
                'sourceHash' => $entry['sourceHash'],
                'assetKeys' => $entry['assetKeys'],
            ],
        ];
    }

    /**
     * Creates a Laravel View Factory with empty finder paths so compiled Blade loops work with zero FS scans.
     */
    private function createLoopEnv(Filesystem $files, PhpEngine $engine): Factory
    {
        $engines = new EngineResolver();
        $engines->register('php', static fn (): PhpEngine => $engine);

        return new Factory($engines, new FileViewFinder($files, []), new Dispatcher());
    }
}
