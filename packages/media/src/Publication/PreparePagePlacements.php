<?php

declare(strict_types=1);

namespace Flex\Media\Publication;

use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Usage\PlacementRepository;

final readonly class PreparePagePlacements
{
    public function __construct(
        private AssetManager $assets,
        private PlacementRepository $placements,
    ) {}

    public function prepareForFile(
        ExecutionContext $ctx,
        string $fileId,
        string $ownerId,
        ImageLocation $location,
    ): ?PreparedPlacement {
        $asset = $this->assets->find($ctx, $fileId);
        if (! $asset instanceof AssetRecord || $asset->visibility !== AssetVisibility::Public || $asset->isRevoked() || $this->assets->isRevoked($ctx, $fileId)) {
            return null;
        }

        $slotKey = $location->slotKey($asset->version);
        $placementId = $this->placements->recordPlacement(
            ctx: $ctx,
            fileId: $asset->id,
            fileVersion: $asset->version,
            ownerKind: 'page',
            ownerId: $ownerId,
            slotKey: $slotKey,
            visibility: $asset->visibility,
        );

        return new PreparedPlacement(
            ref: new PlacementRef($placementId, $asset->version),
            consumer: $ownerId,
            useId: $slotKey,
            profile: 'image',
            sha256: $asset->sha256,
            mimeType: $asset->mimeType,
            sizeBytes: $asset->sizeBytes,
            width: $asset->width ?? 0,
            height: $asset->height ?? 0,
            fileId: $asset->id,
        );
    }
}
