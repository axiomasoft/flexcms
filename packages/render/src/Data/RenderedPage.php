<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

use FlexCMS\Render\RenderMode;

/**
 * Rendered page output with deduplicated styles and preview-only studio trace.
 */
final readonly class RenderedPage
{
    /**
     * @param  list<array<string, mixed>>  $trace
     * @param  list<array{instanceId: string, blockKey: string, slot: string, layer: string, variant: string, fields: list<string>}>  $sourceMap
     */
    public function __construct(
        public string $siteId,
        public string $releaseId,
        public string $pageId,
        public RenderMode $mode,
        public string $html,
        public AssetList $assets,
        public ?SelectedViews $selectedViews,
        public array $trace,
        public int $catalogScans = 0,
        public array $sourceMap = [],
    ) {}
}
