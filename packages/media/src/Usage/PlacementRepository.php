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

    /** The caller must share the same transaction that persists the selected placements. */
    public function inTransaction(): bool
    {
        return $this->connection->transactionLevel() > 0;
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
        $existing = $this->connection->table('cms_med_placements')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('owner_kind', $ownerKind)
            ->where('owner_id', $ownerId)
            ->where('slot_key', $slotKey)
            ->where('file_id', $fileId)
            ->first(['id']);

        $now = gmdate('Y-m-d\TH:i:s.u\Z');
        if ($existing instanceof stdClass && is_string($existing->id ?? null)) {
            $update = [
                'file_version' => $fileVersion,
                'visibility' => $visibility->value,
            ];
            if ($markPublished) {
                $update['first_published_at'] = $now;
            }
            $this->connection->table('cms_med_placements')
                ->where('id', $existing->id)
                ->update($update);

            return $existing->id;
        }

        $id = (string) Str::uuid7();
        $this->connection->table('cms_med_placements')->insert([
            'id' => $id,
            'installation_id' => $ctx->installationId,
            'site_id' => $ctx->scope->scopeId,
            'file_id' => $fileId,
            'file_version' => max(1, $fileVersion),
            'owner_kind' => $ownerKind,
            'owner_id' => $ownerId,
            'slot_key' => $slotKey,
            'visibility' => $visibility->value,
            'first_published_at' => $markPublished ? $now : null,
            'revoked_at' => null,
            'created_at' => $now,
        ]);

        return $id;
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
