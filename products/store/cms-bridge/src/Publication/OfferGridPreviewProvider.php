<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Publication;

use FlexCMS\Content\Contracts\BlockPreviewProvider;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Queries\ListOffers;
use stdClass;

final readonly class OfferGridPreviewProvider implements BlockPreviewProvider
{
    public const string BLOCK_TYPE = 'store.offer-grid';

    public function __construct(private ListOffers $offers) {}

    public function supports(string $blockType): bool
    {
        return $blockType === self::BLOCK_TYPE;
    }

    public function hydratePreview(
        ExecutionContext $scope,
        Principal $viewer,
        Placement $placement,
        stdClass $viewData,
        array $specFields,
        array $lang,
        array $effectiveFields,
        ?object $snapshot = null,
    ): array {
        $limit = (int) ($effectiveFields['limit'] ?? ($specFields['limit']['default'] ?? 8));
        $viewData->limit = $limit;
        $offers = $this->offers->forPreview($scope, $viewer);
        $viewData->items = array_slice($offers, 0, $limit);

        return [];
    }

    public function sourceLink(string $blockType): ?string
    {
        return null;
    }

    public function strictAllowedLayers(string $blockType): bool
    {
        return true;
    }

    public function describeSnapshot(object $snapshot): ?array
    {
        return null;
    }

    public function attachItemMarkers(stdClass $viewData, array $itemTokens): void
    {
        // Offer grid does not attach row-level opaque preview markers.
    }
}
