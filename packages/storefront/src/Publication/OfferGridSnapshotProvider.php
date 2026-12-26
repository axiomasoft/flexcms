<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Publication;

use FlexCMS\Content\Documents\Placement;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Queries\ListOffers;

final readonly class OfferGridSnapshotProvider implements BlockSnapshotProvider
{
    public const string BLOCK_TYPE = 'store.offer-grid';

    public function __construct(private ListOffers $offers) {}

    public function supportsBlock(string $blockType): bool
    {
        return $blockType === self::BLOCK_TYPE;
    }

    public function supportsSource(string $source): bool
    {
        return false;
    }

    public function requiredCollections(Placement $placement): array
    {
        return [];
    }

    public function isLive(string $blockType): bool
    {
        return $blockType === self::BLOCK_TYPE;
    }

    public function planReference(SiteScope $scope, Viewer $viewer, Placement $placement, array $context): ?array
    {
        return null;
    }

    public function loadGroupItems(SiteScope $scope, Viewer $viewer, Manifest $manifest, array $group): ?array
    {
        return null;
    }

    public function resolveLive(SiteScope $scope, Viewer $viewer, Placement $placement, array $context): ?array
    {
        $requestCache = $context['requestCache'] ?? [];
        if (! array_key_exists(self::BLOCK_TYPE, $requestCache)) {
            $requestCache[self::BLOCK_TYPE] = $this->offers->forPage($scope, $viewer);
        }
        $offers = $requestCache[self::BLOCK_TYPE];
        $limit = $placement->overrides['limit'] ?? 8;
        $items = array_slice($offers, 0, $limit);
        $refs = [];
        $entities = [];
        foreach ($items as $offer) {
            $ref = 'offer:'.$offer->variantId;
            $entities[$ref] = get_object_vars($offer);
            $refs[] = $ref;
        }

        $variant = $context['variant'] ?? $placement->variant ?? 'default';

        return [
            'block' => [
                'instance' => $placement->instance,
                'type' => $placement->type,
                'schemaVersion' => $placement->schemaVersion,
                'variant' => $variant ?: 'default',
                'status' => 'ok',
                'fallbackHref' => (string) ($context['canonicalPath'] ?? '/'),
                'data' => compact('limit', 'refs'),
            ],
            'viewData' => (object) ['items' => $items],
            'entities' => $entities,
            'requestCache' => $requestCache,
        ];
    }

    public function prepareSnapshot(SiteScope $scope, Viewer $viewer, string $collection, ?Manifest $base): ?array
    {
        return null;
    }

    public function schemaDefaults(string $blockType): array
    {
        return ['limit' => 8];
    }
}
