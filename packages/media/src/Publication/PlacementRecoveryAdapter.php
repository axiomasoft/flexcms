<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * Recovery replay adapter bound to `flexcms.recovery.media_grants` so PITR recovery
 * (`FlexCMS\System\Recovery\ReplayRestrictions::mediaHandler()`) revokes `cms_med_placements`
 * deterministically without `packages/system` depending directly on `packages/media`.
 */
final readonly class PlacementRecoveryAdapter
{
    public function revokeUse(
        ConnectionInterface $app,
        ?string $siteId,
        string $useId,
        string $changeId,
        int $position,
    ): int {
        $query = $app->table('cms_med_placements')
            ->where(static function (Builder $q) use ($useId): void {
                $q->where('id', $useId)->orWhere('slot_key', $useId);
            })
            ->whereNull('revoked_at');
        if ($siteId !== null && $siteId !== '') {
            $query->where('site_id', $siteId);
        }

        return $query->update(['revoked_at' => $app->raw('CURRENT_TIMESTAMP')]);
    }

    public function revokeSource(
        ConnectionInterface $app,
        ?string $siteId,
        string $fileId,
        string $changeId,
        int $position,
    ): int {
        $query = $app->table('cms_med_placements')
            ->where('file_id', $fileId)
            ->whereNull('revoked_at');
        if ($siteId !== null && $siteId !== '') {
            $query->where('site_id', $siteId);
        }

        return $query->update(['revoked_at' => $app->raw('CURRENT_TIMESTAMP')]);
    }
}
