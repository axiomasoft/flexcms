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
use Flex\Dam\Enums\AssetVisibility;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Usage\PlacementRepository;

/**
 * Media-backed implementation of core/dam's AssetPicker port.
 */
final readonly class MediaPicker implements AssetPicker
{
    public function __construct(
        private AssetManager $assets,
        private PlacementRepository $placements,
        private MediaUrlBuilder $urls,
    ) {}

    public function page(ExecutionContext $ctx, ?string $after = null, ?string $search = null, int $limit = 30): AssetPickerPage
    {
        $page = $this->assets->list($ctx, search: $search, after: $after, limit: $limit);

        $items = [];
        foreach ($page->items as $asset) {
            $thumb = $asset->visibility === AssetVisibility::Public && ! $asset->isRevoked()
                ? $this->urls->publicUrl(
                    $ctx->scope->scopeId,
                    $asset->shortId,
                    $asset->version,
                    $this->urls->specHash(400, 400, 'cover', 80, 'webp', $asset->focalX, $asset->focalY),
                    $asset->slug,
                    400,
                    'webp',
                )
                : null;
            $items[] = new AssetPickerItem(
                fileId: $asset->id,
                version: $asset->version,
                shortId: $asset->shortId,
                slug: $asset->slug,
                thumbnail: $thumb,
                visibility: $asset->visibility->value,
                focalX: $asset->focalX,
                focalY: $asset->focalY,
            );
        }

        return new AssetPickerPage($items, $page->nextCursor);
    }

    public function find(ExecutionContext $ctx, string $fileId): ?AssetRecord
    {
        return $this->assets->find($ctx, $fileId);
    }

    public function upload(ExecutionContext $ctx, AssetUpload $upload): AssetRecord
    {
        return $this->assets->upload($ctx, $upload);
    }

    /** @return list<AssetPlacementUse> */
    public function uses(ExecutionContext $ctx, string $fileId): array
    {
        $rows = $this->placements->listForFile($ctx, $fileId);
        $out = [];
        foreach ($rows as $row) {
            $out[] = new AssetPlacementUse(
                placementId: is_string($row->id ?? null) ? $row->id : '',
                fileVersion: isset($row->file_version) && is_numeric($row->file_version) ? (int) $row->file_version : 1,
                ownerKind: is_string($row->owner_kind ?? null) ? $row->owner_kind : '',
                ownerId: is_string($row->owner_id ?? null) ? $row->owner_id : '',
                slotKey: is_string($row->slot_key ?? null) ? $row->slot_key : '',
                locale: $ctx->locale,
                revoked: ($row->revoked_at ?? null) !== null,
            );
        }

        return $out;
    }

    public function revokeUse(ExecutionContext $ctx, string $placementId): bool
    {
        return $this->placements->markRevoked($ctx, $placementId) > 0;
    }
}
