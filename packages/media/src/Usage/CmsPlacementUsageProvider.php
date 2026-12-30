<?php

declare(strict_types=1);

namespace FlexCMS\Media\Usage;

use FlexCMS\Dam\Contracts\AssetUsageProvider;
use FlexCMS\Dam\Data\AssetUsage;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Reports active media placements stored in `cms_med_placements` so 5-stage GC
 * never deletes or unpins an asset referenced by a live page or block.
 */
final readonly class CmsPlacementUsageProvider implements AssetUsageProvider
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    /** @return iterable<AssetUsage> */
    public function usagesOf(ExecutionContext $ctx, string $fileId): iterable
    {
        $rows = $this->connection->table('cms_med_placements')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('file_id', $fileId)
            ->whereNull('revoked_at')
            ->get(['owner_kind', 'owner_id', 'slot_key']);

        foreach ($rows as $row) {
            $ownerKind = is_string($row->owner_kind ?? null) ? $row->owner_kind : 'page';
            $ownerId = is_string($row->owner_id ?? null) ? $row->owner_id : '';
            $slotKey = is_string($row->slot_key ?? null) ? $row->slot_key : '';

            yield new AssetUsage(
                ownerKind: $ownerKind,
                ownerId: $ownerId,
                slotKey: $slotKey,
                reason: sprintf('cms_med_placements:%s:%s:%s', $ownerKind, $ownerId, $slotKey),
            );
        }
    }
}
