<?php

declare(strict_types=1);

namespace FlexCMS\Content\Contracts;

use FlexCMS\Content\Documents\Placement;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use stdClass;

/**
 * Extension contract allowing optional modules (e.g. Pickup Points, Storefront Offer Grid)
 * to supply preview view data, editor snapshot metadata, and preview marker hooks without
 * CMS Content importing concrete module classes or hardcoding block types.
 */
interface BlockPreviewProvider
{
    public function supports(string $blockType): bool;

    /**
     * Populates block preview viewData and returns the list of actually rendered item keys.
     *
     * @param  array<string, mixed>  $specFields
     * @param  array<string, mixed>  $lang
     * @param  array<string, mixed>  $effectiveFields
     * @return list<string> Rendered item keys (for row-level preview markers)
     */
    public function hydratePreview(
        ExecutionContext $scope,
        Principal $viewer,
        Placement $placement,
        stdClass $viewData,
        array $specFields,
        array $lang,
        array $effectiveFields,
        ?object $snapshot = null,
    ): array;

    /**
     * Optional sourceLink identifier attached to preview markers for this block type.
     */
    public function sourceLink(string $blockType): ?string;

    /**
     * Whether field resolution should strictly honor `allowedLayers` for this block type.
     */
    public function strictAllowedLayers(string $blockType): bool;

    /**
     * Builds editor form snapshot metadata (revision, sourceDigest, itemKeys, count).
     *
     * @return ?array{revision: string, sourceDigest: string, itemKeys: list<string>, count: int}
     */
    public function describeSnapshot(object $snapshot): ?array;

    /**
     * Attaches row-level opaque preview references onto rendered viewData items.
     *
     * @param  array<string, string>  $itemTokens
     */
    public function attachItemMarkers(stdClass $viewData, array $itemTokens): void;
}
