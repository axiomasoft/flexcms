<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use CoreX\Context\ExecutionContext;
use CoreX\Context\ScopeDimension;
use CoreX\Media\Contracts\AssetManager;
use CoreX\Media\Data\AssetRecord;
use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;
use Tenant\Enums\IsolationMode;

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
    public function pair(SiteScope $site, PlacementRef $ref): array
    {
        $row = $this->connection->table('cms_med_placements')
            ->where('installation_id', $site->installationId)
            ->where('site_id', $site->siteId)
            ->where('id', $ref->id)
            ->first();

        if (! is_object($row)) {
            throw new Denied('hidden', 404);
        }

        $fileId = is_string($row->file_id ?? null) ? $row->file_id : '';
        $ctx = $this->contextFor($site);
        $asset = $this->assets->find($ctx, $fileId);
        if (! $asset instanceof AssetRecord) {
            throw new Denied('hidden', 404);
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

    public function allowed(SiteScope $site, object $asset, object $placement): void
    {
        $fileId = is_string($placement->file_ref ?? null) ? $placement->file_ref : '';
        if (($placement->revoked_at ?? null) !== null) {
            throw new Denied('revoked', 410);
        }

        if ($this->assets->isRevoked($this->contextFor($site), $fileId)) {
            throw new Denied('revoked', 410);
        }
    }

    public function isPublishedPlacementActive(
        SiteScope $scope,
        string $placementId,
        int $version,
        string $fileId,
    ): bool {
        if ($this->assets->isRevoked($this->contextFor($scope), $fileId)) {
            return false;
        }

        return $this->placements->isPlacementActive(
            $scope->installationId,
            $scope->siteId,
            $placementId,
            $fileId,
            $version,
        );
    }

    private function contextFor(SiteScope $site): ExecutionContext
    {
        return new ExecutionContext(
            installationId: $site->installationId,
            tenantId: $site->accountId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($site->accountId, 'site', $site->siteId),
            locale: $site->locale,
            channel: 'web',
            restoreEpoch: $site->physical->restoreEpoch,
        );
    }
}
