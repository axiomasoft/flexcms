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
use FlexCMS\Render\Data\SourceMapCollector;
use FlexCMS\Render\Data\ThemeSelection;
use FlexCMS\Render\Internal\PathGuard;
use FlexCMS\Render\Internal\TemplateGuard;
use FlexCMS\Render\Themes\BuildLayers;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Illuminate\View\ViewFinderInterface;

/**
 * Renders pre-resolved PagePresentation using precompiled Blade templates and site-bound layers.
 */
final class RenderPage
{
    public function __construct(
        private readonly BuildLayers $buildLayers = new BuildLayers,
        private readonly ResolveVariant $resolveVariant = new ResolveVariant,
        private readonly CollectAssets $collectAssets = new CollectAssets,
    ) {}

    public function handle(
        object $scope,
        PagePresentation $presentation,
        RenderMode $mode,
    ): RenderedPage {
        $scansBefore = PathGuard::directoryScanCount();
        $finderLookups = 0;

        $siteId = SiteContext::siteIdOf($scope);
        $registry = $presentation->registry;
        $layers = $this->buildLayers->handle($scope, new ThemeSelection($presentation->theme), $registry);

        $files = new Filesystem;
        $engine = new PhpEngine($files);
        $viewFactory = $this->createLoopEnv($files, $engine, $finderLookups);

        $fragments = [];
        $selectedEntries = [];
        $trace = [];
        $sourceMap = [];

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
                $sourceMap[] = SourceMapCollector::entry(
                    $block,
                    $renderedBlock['selected']['layer'],
                    $renderedBlock['selected']['variant'],
                );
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
        if ($mode === RenderMode::Public && $assets->scripts !== []) {
            throw new DomainException('forbidden_public_js');
        }
        $catalogScans = (PathGuard::directoryScanCount() - $scansBefore) + $finderLookups;

        return new RenderedPage(
            siteId: $siteId,
            releaseId: $registry->releaseId,
            pageId: $presentation->pageId,
            mode: $mode,
            html: $html,
            assets: $assets,
            selectedViews: $mode === RenderMode::Preview ? $selectedViews : null,
            trace: $trace,
            catalogScans: $catalogScans,
            sourceMap: $sourceMap,
        );
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $blockLayers
     * @return array{
     *     html: string,
     *     selected: array{
     *         instanceId: string,
     *         blockKey: string,
     *         layer: string,
     *         variant: string,
     *         assetKeys: list<string>,
     *         jsKeys: list<string>
     *     },
     *     trace: array<string, mixed>
     * }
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
        if ($mode === RenderMode::Public && (($entry['jsKeys'] ?? []) !== [])) {
            throw new DomainException("forbidden_public_js:{$block->blockKey}:{$resolved['variant']}");
        }
        $compiledKey = $entry['rootAlias'].':'.$entry['path'];
        $compiledMeta = $registry->compiledViewMeta($mode, $compiledKey);
        $compiledPath = $registry->compiledViewFile($mode, $compiledKey);

        $actualSize = filesize($compiledPath);
        $actualHash = hash_file('sha256', $compiledPath);
        if (
            $actualSize === false
            || $actualSize !== $compiledMeta['bytes']
            || $actualHash === false
            || ! hash_equals($compiledMeta['sha256'], $actualHash)
        ) {
            throw new DomainException("compiled_view_mismatch:{$compiledKey}");
        }

        $header = (string) file_get_contents($compiledPath, false, null, 0, 256);
        $expectedHeader = "release={$registry->releaseId} mode={$mode->value} hash={$entry['sourceHash']}";
        if (! str_contains($header, $expectedHeader)) {
            throw new DomainException("compiled_view_mismatch:{$compiledKey}");
        }

        $html = SourceMapCollector::annotateHtml(
            html: trim($engine->get($compiledPath, ['view' => $block->viewData, '__env' => $viewFactory])),
            mode: $mode,
            blockKey: $block->blockKey,
            instanceId: $block->instanceId,
            layer: $resolved['layer'],
            variant: $resolved['variant'],
        );

        return [
            'html' => $html,
            'selected' => [
                'instanceId' => $block->instanceId,
                'blockKey' => $block->blockKey,
                'layer' => $resolved['layer'],
                'variant' => $resolved['variant'],
                'assetKeys' => $entry['assetKeys'],
                'jsKeys' => $entry['jsKeys'] ?? [],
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
                'jsKeys' => $entry['jsKeys'] ?? [],
            ],
        ];
    }

    /**
     * Creates a Laravel View Factory with an empty, scan-instrumented finder so loops work without FS scans.
     */
    private function createLoopEnv(Filesystem $files, PhpEngine $engine, int &$finderLookups): Factory
    {
        $engines = new EngineResolver;
        $engines->register('php', static fn (): PhpEngine => $engine);

        $innerFinder = new FileViewFinder($files, []);
        $countingFinder = new class($innerFinder, $finderLookups) implements ViewFinderInterface
        {
            public function __construct(
                private readonly FileViewFinder $inner,
                private int &$lookups,
            ) {}

            public function find($view): string
            {
                $this->lookups++;

                return $this->inner->find($view);
            }

            public function addLocation($location): void
            {
                $this->inner->addLocation($location);
            }

            /** @param array<mixed>|string $hints */
            public function addNamespace($namespace, $hints): void
            {
                $this->inner->addNamespace($namespace, $hints);
            }

            /** @param array<mixed>|string $hints */
            public function prependNamespace($namespace, $hints): void
            {
                $this->inner->prependNamespace($namespace, $hints);
            }

            /** @param array<mixed>|string $hints */
            public function replaceNamespace($namespace, $hints): void
            {
                $this->inner->replaceNamespace($namespace, $hints);
            }

            public function addExtension($extension): void
            {
                $this->inner->addExtension($extension);
            }

            public function flush(): void
            {
                $this->inner->flush();
            }
        };

        return new Factory($engines, $countingFinder, new Dispatcher);
    }
}
