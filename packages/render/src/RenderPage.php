<?php

declare(strict_types=1);

namespace Flex\Render;

use DomainException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Assets\CollectAssets;
use Flex\Render\Data\BlockPresentation;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\PagePresentation;
use Flex\Render\Data\RenderedPage;
use Flex\Render\Data\SelectedViews;
use Flex\Render\Data\SourceMapCollector;
use Flex\Render\Data\ThemeSelection;
use Flex\Render\Internal\PathGuard;
use Flex\Render\Internal\TemplateGuard;
use Flex\Render\Themes\BuildLayers;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Illuminate\View\ViewFinderInterface;

/**
 * Renders pre-resolved PagePresentation using precompiled Blade templates and site-bound layers.
 *
 * Stateless and Octane-safe: Filesystem, PhpEngine, and EngineResolver are reused across renders.
 * Public renders execute OPcache-backed compiled views without per-request SHA-256 rehashing;
 * preview renders verify compiled view integrity once per handle() call.
 */
final class RenderPage
{
    private readonly Filesystem $files;

    private readonly PhpEngine $engine;

    private readonly EngineResolver $engines;

    public function __construct(
        private readonly BuildLayers $buildLayers = new BuildLayers,
        private readonly ResolveVariant $resolveVariant = new ResolveVariant,
        private readonly CollectAssets $collectAssets = new CollectAssets,
    ) {
        $this->files = new Filesystem;
        $this->engine = new PhpEngine($this->files);
        $this->engines = new EngineResolver;
        $engine = $this->engine;
        $this->engines->register('php', static fn (): PhpEngine => $engine);
    }

    public function handle(
        ExecutionContext $scope,
        PagePresentation $presentation,
        RenderMode $mode,
    ): RenderedPage {
        $scansBefore = PathGuard::directoryScanCount();
        $finderLookups = 0;

        $siteId = $scope->scope->scopeId;
        $registry = $presentation->registry;
        $layers = $this->buildLayers->handle($scope, new ThemeSelection($presentation->theme), $registry);

        $viewFactory = $this->createLoopEnv($finderLookups);

        $fragments = [];
        $selectedEntries = [];
        $trace = [];
        $sourceMap = [];
        /** @var array<string, true> $verifiedPaths Per-render verification memo (never persisted across calls). */
        $verifiedPaths = [];

        foreach ($presentation->blocks as $block) {
            $renderedBlock = $this->renderBlock(
                $block,
                $registry,
                $layers->forBlock($block->blockKey),
                $mode,
                $viewFactory,
                $verifiedPaths,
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
     * @param  array<string, true>  $verifiedPaths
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
        Factory $viewFactory,
        array &$verifiedPaths,
    ): array {
        $spec = $registry->require($block->blockKey);
        $spec->assertSlotAllowed($block->slot);

        $resolved = $this->resolveVariant->resolve(
            $blockLayers,
            $spec->allowFallback,
            $spec->viewContract,
            $block->variant,
        );

        $entry = $blockLayers[$resolved->layer][$resolved->variant];
        if ($mode === RenderMode::Public && (($entry['jsKeys'] ?? []) !== [])) {
            throw new DomainException("forbidden_public_js:{$block->blockKey}:{$resolved->variant}");
        }
        $compiledKey = $entry['rootAlias'].':'.$entry['path'];
        $compiledPath = $registry->compiledViewFile($mode, $compiledKey);

        if ($mode === RenderMode::Preview) {
            $compiledMeta = $registry->compiledView($mode, $compiledKey);
            $expectedHeader = "release={$registry->releaseId} mode={$mode->value} hash={$entry['sourceHash']}";
            $verifyKey = $compiledPath.'|'.$expectedHeader;
            if (! isset($verifiedPaths[$verifyKey])) {
                $bytes = @file_get_contents($compiledPath);
                if (
                    ! is_string($bytes)
                    || strlen($bytes) !== $compiledMeta->bytes
                    || ! hash_equals($compiledMeta->sha256, hash('sha256', $bytes))
                    || ! str_contains(substr($bytes, 0, 256), $expectedHeader)
                ) {
                    throw new DomainException("compiled_view_mismatch:{$compiledKey}");
                }
                $verifiedPaths[$verifyKey] = true;
            }
        }

        $html = SourceMapCollector::annotateHtml(
            html: trim($this->engine->get($compiledPath, ['view' => $block->viewData, '__env' => $viewFactory])),
            mode: $mode,
            blockKey: $block->blockKey,
            instanceId: $block->instanceId,
            layer: $resolved->layer,
            variant: $resolved->variant,
        );

        return [
            'html' => $html,
            'selected' => [
                'instanceId' => $block->instanceId,
                'blockKey' => $block->blockKey,
                'layer' => $resolved->layer,
                'variant' => $resolved->variant,
                'assetKeys' => $entry['assetKeys'],
                'jsKeys' => $entry['jsKeys'] ?? [],
            ],
            'trace' => [
                'instanceId' => $block->instanceId,
                'blockKey' => $block->blockKey,
                'requestedVariant' => $block->variant,
                'layer' => $resolved->layer,
                'variant' => $resolved->variant,
                'view' => $resolved->view,
                'fallback' => $resolved->fallback,
                'sourceHash' => $entry['sourceHash'],
                'assetKeys' => $entry['assetKeys'],
                'jsKeys' => $entry['jsKeys'] ?? [],
            ],
        ];
    }

    /**
     * Creates a Laravel View Factory with an empty, scan-instrumented finder so loops work without FS scans.
     */
    private function createLoopEnv(int &$finderLookups): Factory
    {
        $innerFinder = new FileViewFinder($this->files, []);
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

        return new Factory($this->engines, $countingFinder, new Dispatcher);
    }
}
