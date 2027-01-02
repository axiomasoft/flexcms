<?php

declare(strict_types=1);

namespace Flex\Media\Publication;

use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetStatus;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Dam\Exceptions\MediaNotFoundException;
use Flex\Dam\Exceptions\MediaRevokedException;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PlacementVisibilityService
{
    public function __construct(
        private ConnectionInterface $connection,
        private AssetManager $assets,
    ) {}

    public function requirePlacement(ExecutionContext $scope, PlacementRef $ref, bool $published = false): PreparedPlacement
    {
        $placement = $this->receipt($scope, $ref, $published);
        $this->verifiedBytes($scope, $placement);

        return $placement;
    }

    /** @return array{PreparedPlacement, string}|null */
    public function publishedImage(ExecutionContext $scope, PlacementRef $ref): ?array
    {
        try {
            $placement = $this->receipt($scope, $ref, true);

            return [$placement, $this->verifiedBytes($scope, $placement)];
        } catch (MediaNotFoundException|MediaRevokedException) {
            return null;
        }
    }

    private function receipt(ExecutionContext $scope, PlacementRef $ref, bool $published): PreparedPlacement
    {
        $row = $this->connection->table('cms_med_placements')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('id', $ref->id)
            ->where('owner_kind', 'page')
            ->where('file_version', $ref->version)
            ->where('visibility', AssetVisibility::Public->value)
            ->first();

        if ($scope->scope->scopeType !== 'site'
            || ! $row instanceof stdClass
            || ($published && $row->first_published_at === null)
            || ! is_string($row->file_id) || ! is_string($row->owner_id) || ! is_string($row->slot_key)
            || ! ImageLocation::fromSlotKey($row->slot_key, $ref->version) instanceof ImageLocation) {
            throw new MediaNotFoundException;
        }

        if ($row->revoked_at !== null) {
            throw new MediaRevokedException($row->file_id);
        }

        $asset = $this->assets->find($scope, $row->file_id);
        if (! $asset instanceof AssetRecord || $asset->version !== $ref->version || ! self::isPublicImage($asset)) {
            throw new MediaNotFoundException;
        }

        return new PreparedPlacement(
            $ref, $row->owner_id, $row->slot_key, 'image', $asset->sha256,
            $asset->mimeType, $asset->sizeBytes, (int) $asset->width, (int) $asset->height, $asset->id,
        );
    }

    public static function isPublicImage(AssetRecord $asset): bool
    {
        return $asset->visibility === AssetVisibility::Public && $asset->status === AssetStatus::Active
            && ! $asset->deletedAt instanceof \DateTimeImmutable && ! $asset->revokedAt instanceof \DateTimeImmutable && $asset->blobId !== null
            && in_array($asset->mimeType, AssetUpload::PAGE_IMAGE_TYPES, true)
            && ($asset->width ?? 0) > 0 && ($asset->height ?? 0) > 0 && $asset->sizeBytes > 0 && $asset->version > 0;
    }

    /** @return array{AssetRecord, string} */
    public function previewImage(ExecutionContext $scope, string $fileId): array
    {
        $asset = $this->assets->find($scope, $fileId);
        if (! $asset instanceof AssetRecord || ! self::isPublicImage($asset)) {
            throw new MediaNotFoundException;
        }

        return [$asset, $this->verifiedBytes($scope, $asset)];
    }

    private function verifiedBytes(ExecutionContext $scope, PreparedPlacement|AssetRecord $placement): string
    {
        // AssetManager checks the tombstone before opening the current Vaulter object.
        $stream = $this->assets->openReadStream($scope, $placement instanceof AssetRecord ? $placement->id : $placement->fileId);
        try {
            $bytes = stream_get_contents($stream, $placement->sizeBytes + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) !== $placement->sizeBytes || ! hash_equals($placement->sha256, hash('sha256', $bytes))) {
            throw new MediaNotFoundException;
        }

        return $bytes;
    }
}
