<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Publication;

use FlexCMS\Content\Documents\Placement;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use FlexCMS\Publication\Data\Manifest;
use FlexStore\Core\Data\OfferItem;
use FlexStore\Core\Queries\ListOffers;
use InvalidArgumentException;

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

    public function planReference(object $scope, object $viewer, Placement $placement, array $context): ?array
    {
        return null;
    }

    public function loadGroupItems(object $scope, object $viewer, Manifest $manifest, array $group): ?array
    {
        return null;
    }

    public function resolveLive(object $scope, object $viewer, Placement $placement, array $context): array
    {
        if (! $scope instanceof ExecutionContext || ! $viewer instanceof Principal) {
            throw new InvalidArgumentException('OfferGridSnapshotProvider requires ExecutionContext and Principal.');
        }
        /** @var array<string, mixed> $requestCache */
        $requestCache = is_array($context['requestCache'] ?? null) ? $context['requestCache'] : [];
        if (! array_key_exists(self::BLOCK_TYPE, $requestCache)) {
            $requestCache[self::BLOCK_TYPE] = $this->offers->forPage($scope, $viewer);
        }
        $offers = is_array($requestCache[self::BLOCK_TYPE]) ? $requestCache[self::BLOCK_TYPE] : [];
        $limit = is_int($placement->overrides['limit'] ?? null) ? $placement->overrides['limit'] : 8;
        $items = array_slice($offers, 0, $limit);
        $refs = [];
        /** @var array<string, array<string, mixed>> $entities */
        $entities = [];
        foreach ($items as $offer) {
            if (! $offer instanceof OfferItem) {
                continue;
            }
            $ref = 'offer:'.$offer->variantId;
            /** @var array<string, mixed> $vars */
            $vars = get_object_vars($offer);
            $entities[$ref] = $vars;
            $refs[] = $ref;
        }

        $variantRaw = $context['variant'] ?? $placement->variant ?? 'default';
        $variant = is_string($variantRaw) && $variantRaw !== '' ? $variantRaw : 'default';

        return [
            'block' => [
                'instance' => $placement->instance,
                'type' => $placement->type,
                'schemaVersion' => $placement->schemaVersion,
                'variant' => $variant,
                'status' => 'ok',
                'fallbackHref' => (string) ($context['canonicalPath'] ?? '/'),
                'data' => ['limit' => $limit, 'refs' => $refs],
            ],
            'viewData' => (object) ['items' => $items],
            'entities' => $entities,
            'requestCache' => $requestCache,
        ];
    }

    public function prepareSnapshot(object $scope, object $viewer, string $collection, ?Manifest $base): ?array
    {
        return null;
    }

    public function schemaDefaults(string $blockType): array
    {
        return ['limit' => 8];
    }
}
