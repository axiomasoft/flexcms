<?php

declare(strict_types=1);

namespace Flex\Media\Filament;

use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Data\AssetPickerItem;
use Flex\Dam\Data\AssetPickerPage;
use Flex\Dam\Data\AssetPlacementUse;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Publication\ImageLocation;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Usage\PlacementRepository;

/**
 * Media-backed implementation of core/dam's AssetPicker port.
 */
final readonly class MediaPicker implements AssetPicker
{
    public function __construct(
        private AssetManager $assets,
        private PlacementRepository $placements,
    ) {}

    public function page(ExecutionContext $ctx, ?string $after = null, ?string $search = null, int $limit = 30): AssetPickerPage
    {
        $page = $this->assets->list($ctx, search: $search, after: $after, limit: $limit);

        $items = [];
        foreach ($page->items as $asset) {
            if (! PlacementVisibilityService::isPublicImage($asset)) {
                continue;
            }
            $items[] = new AssetPickerItem(
                fileId: $asset->id,
                version: $asset->version,
                shortId: $asset->shortId,
                slug: $asset->slug,
                thumbnail: MediaUrlBuilder::previewUrl($ctx, $asset),
                visibility: $asset->visibility->value,
                focalX: $asset->focalX,
                focalY: $asset->focalY,
            );
        }

        return new AssetPickerPage($items, $page->nextCursor);
    }

    public function find(ExecutionContext $ctx, string $fileId): ?AssetRecord
    {
        $asset = $this->assets->find($ctx, $fileId);

        return $asset instanceof AssetRecord && PlacementVisibilityService::isPublicImage($asset)
            && ! $this->assets->isRevoked($ctx, $fileId) ? $asset : null;
    }

    public function upload(ExecutionContext $ctx, AssetUpload $upload): AssetRecord
    {
        return $this->assets->upload($ctx, $upload);
    }

    /** @return list<AssetPlacementUse> */
    public function uses(ExecutionContext $ctx, string $fileId): array
    {
        if (! $this->assets->find($ctx, $fileId) instanceof AssetRecord) {
            return [];
        }
        $rows = $this->placements->listForFile($ctx, $fileId);
        $out = [];
        foreach ($rows as $row) {
            if (! is_numeric($row->file_version) || ! is_string($row->slot_key)) {
                throw new \UnexpectedValueException('Invalid stored image location.');
            }
            $version = (int) $row->file_version;
            $slot = $row->slot_key;
            $location = $row->owner_kind === 'page' ? ImageLocation::fromSlotKey($slot, $version) : null;
            $out[] = new AssetPlacementUse(
                placementId: is_string($row->id ?? null) ? $row->id : '',
                fileVersion: $version,
                ownerKind: is_string($row->owner_kind ?? null) ? $row->owner_kind : '',
                ownerId: is_string($row->owner_id ?? null) ? $row->owner_id : '',
                slotKey: $location->fieldId ?? $slot,
                locale: $location->locale ?? $ctx->locale,
                revoked: ($row->revoked_at ?? null) !== null,
                instance: $location?->instance,
            );
        }

        return $out;
    }

    public function revokeUse(ExecutionContext $ctx, string $placementId): bool
    {
        return $this->placements->markRevoked($ctx, $placementId) > 0;
    }
}
