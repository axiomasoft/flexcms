<?php

declare(strict_types=1);

namespace Flex\Media\Usage;

use Flex\Dam\Enums\AssetVisibility;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use stdClass;

/**
 * Owns persistence for `cms_med_placements` and `cms_med_presets`.
 */
final readonly class PlacementRepository
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    /**
     * @param  list<string>  $ids
     * @return array<string, bool> Publication state of each locked placement.
     */
    public function lockForPublication(ExecutionContext $ctx, array $ids, ConnectionInterface $transaction): array
    {
        if ($transaction !== $this->connection || $transaction->transactionLevel() === 0) {
            throw new \LogicException('Placements must be locked in the publication transaction.');
        }

        $rows = $transaction->table('cms_med_placements')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->whereIn('id', $ids)
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'first_published_at']);
        $published = [];
        foreach ($rows as $row) {
            if (is_string($row->id)) {
                $published[$row->id] = $row->first_published_at !== null;
            }
        }

        return $published;
    }

    public function recordPlacement(
        ExecutionContext $ctx,
        string $fileId,
        int $fileVersion,
        string $ownerKind,
        string $ownerId,
        string $slotKey,
        AssetVisibility $visibility = AssetVisibility::Public,
        bool $markPublished = false,
    ): string {
        $identity = [
            'installation_id' => $ctx->installationId,
            'site_id' => $ctx->scope->scopeId,
            'owner_kind' => $ownerKind,
            'owner_id' => $ownerId,
            'slot_key' => $slotKey,
            'file_id' => $fileId,
        ];
        $now = gmdate('Y-m-d\TH:i:s.u\Z');
        $id = (string) Str::uuid7();
        $inserted = $this->connection->table('cms_med_placements')->insertOrIgnore($identity + [
            'id' => $id,
            'file_version' => $fileVersion,
            'visibility' => $visibility->value,
            'first_published_at' => $markPublished ? $now : null,
            'revoked_at' => null,
            'created_at' => $now,
        ]);
        if ($inserted === 1) {
            return $id;
        }

        // A concurrent preparation may have inserted this use. Never retarget a prior grant.
        $existing = $this->connection->table('cms_med_placements')
            ->where($identity)
            ->where('file_version', $fileVersion)
            ->where('visibility', $visibility->value)
            ->whereNull('revoked_at')
            ->value('id');
        if (! is_string($existing)) {
            throw new \RuntimeException('placement_conflict', 409);
        }
        if ($markPublished && $this->confirmPublished($ctx->installationId, $ctx->scope->scopeId, $existing) === 0
            && ! $this->isPlacementActive($ctx->installationId, $ctx->scope->scopeId, $existing, $fileId, $fileVersion)) {
            throw new \RuntimeException('placement_conflict', 409);
        }

        return $existing;
    }

    public function hasPagePlacement(ExecutionContext $scope, string $fileId): bool
    {
        return $this->connection->table('cms_med_placements')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->whereIn('owner_kind', ['page', 'cms.page'])
            ->whereNotNull('first_published_at')
            ->where('file_id', $fileId)
            ->exists();
    }

    /** @return list<stdClass> */
    public function listForFile(ExecutionContext $ctx, string $fileId): array
    {
        /** @var list<stdClass> $rows */
        $rows = $this->connection->table('cms_med_placements')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('file_id', $fileId)
            ->orderBy('created_at')
            ->get()
            ->all();

        return $rows;
    }

    public function markRevoked(ExecutionContext $ctx, string $placementId): int
    {
        return $this->connection->table('cms_med_placements')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('id', $placementId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => gmdate('Y-m-d\TH:i:s.u\Z')]);
    }

    public function isPlacementActive(
        string $installationId,
        string $siteId,
        string $placementId,
        string $fileId,
        int $fileVersion,
    ): bool {
        return $this->connection->table('cms_med_placements')
            ->where('installation_id', $installationId)
            ->where('site_id', $siteId)
            ->where('id', $placementId)
            ->where('file_id', $fileId)
            ->where('file_version', $fileVersion)
            ->whereNotNull('first_published_at')
            ->whereNull('revoked_at')
            ->exists();
    }

    public function confirmPublished(string $installationId, string $siteId, string $placementId): int
    {
        return $this->connection->table('cms_med_placements')
            ->where('installation_id', $installationId)
            ->where('site_id', $siteId)
            ->where('id', $placementId)
            ->whereNull('first_published_at')
            ->whereNull('revoked_at')
            ->update(['first_published_at' => gmdate('Y-m-d\TH:i:s.u\Z')]);
    }

    /** @param list<string> $formats */
    public function upsertPreset(
        ExecutionContext $ctx,
        string $presetKey,
        int $width,
        ?int $height,
        string $fit,
        array $formats,
        int $quality,
        string $specHash,
    ): void {
        $this->connection->table('cms_med_presets')->updateOrInsert(
            [
                'installation_id' => $ctx->installationId,
                'site_id' => $ctx->scope->scopeId,
                'preset_key' => $presetKey,
            ],
            [
                'width' => $width,
                'height' => $height,
                'fit' => $fit,
                'formats' => json_encode($formats, JSON_THROW_ON_ERROR),
                'quality' => $quality,
                'spec_hash' => $specHash,
            ],
        );
    }
}
