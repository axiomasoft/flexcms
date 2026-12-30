<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use FlexCMS\Dam\Contracts\AssetManager;
use FlexCMS\Dam\Data\AssetRecord;
use FlexCMS\Dam\Exceptions\MediaNotFoundException;
use FlexCMS\Dam\Exceptions\MediaRevokedException;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Media\Usage\PlacementRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * Verifies media placements and tombstones during publication and live reads.
 * Replaces legacy MediaGrantRepository + RestrictionJournal bridge.
 */
final readonly class PlacementVisibilityService
{
    public function __construct(
        private ConnectionInterface $connection,
        private AssetManager $assets,
        private PlacementRepository $placements,
    ) {}

    /** @return array{0: object, 1: object} */
    public function pair(ExecutionContext $site, PlacementRef $ref): array
    {
        $row = $this->connection->table('cms_med_placements')
            ->where('installation_id', $site->installationId)
            ->where('site_id', $site->scope->scopeId)
            ->where('id', $ref->id)
            ->first();

        if (! is_object($row)) {
            throw new MediaNotFoundException('hidden');
        }

        $fileId = is_string($row->file_id ?? null) ? $row->file_id : '';
        $asset = $this->assets->find($site, $fileId);
        if (! $asset instanceof AssetRecord) {
            throw new MediaNotFoundException('hidden');
        }

        $rowId = is_string($row->id ?? null) ? $row->id : '';
        $fileVersion = isset($row->file_version) && is_numeric($row->file_version) ? (int) $row->file_version : 1;
        $ownerId = is_string($row->owner_id ?? null) ? $row->owner_id : '';
        $slotKey = is_string($row->slot_key ?? null) ? $row->slot_key : '';

        $placement = (object) [
            'placement_id' => $rowId,
            'file_version' => $fileVersion,
            'owner_id' => $ownerId,
            'consumer' => $ownerId,
            'slot_key' => $slotKey,
            'use_id' => $slotKey,
            'file_ref' => $fileId,
            'locale' => $site->locale,
            'location_hash' => hash('sha256', json_encode([$ownerId, $slotKey], JSON_THROW_ON_ERROR)),
            'profile' => 'image',
            'sha256' => $asset->sha256,
            'mime_type' => $asset->mimeType,
            'size_bytes' => $asset->sizeBytes,
            'width' => $asset->width ?? 0,
            'height' => $asset->height ?? 0,
            'revoked_at' => $row->revoked_at,
        ];

        return [$asset, $placement];
    }

    public function allowed(ExecutionContext $site, object $asset, object $placement): void
    {
        $fileId = is_string($placement->file_ref ?? null) ? $placement->file_ref : '';
        if (($placement->revoked_at ?? null) !== null) {
            throw new MediaRevokedException($fileId, 'revoked');
        }

        if ($this->assets->isRevoked($site, $fileId)) {
            throw new MediaRevokedException($fileId, 'revoked');
        }
    }

    public function isPublishedPlacementActive(
        ExecutionContext $scope,
        string $placementId,
        int $version,
        string $fileId,
    ): bool {
        if ($this->assets->isRevoked($scope, $fileId)) {
            return false;
        }

        return $this->placements->isPlacementActive(
            $scope->installationId,
            $scope->scope->scopeId,
            $placementId,
            $fileId,
            $version,
        );
    }
}
