<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Ordered list of selected block views for a rendered page, input to CollectAssets::handle().
 */
final readonly class SelectedViews
{
    /**
     * @param list<array{
     *     instanceId: string,
     *     blockKey: string,
     *     layer: string,
     *     variant: string,
     *     assetKeys: list<string>,
     *     jsKeys?: list<string>
     * }> $entries
     */
    public function __construct(
        public string $siteId,
        public string $theme,
        public array $entries,
    ) {}
}
