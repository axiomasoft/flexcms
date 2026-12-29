<?php

declare(strict_types=1);

namespace FlexCMS\Setup;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

final readonly class SetupStepRepository
{
    public function hasCompletedStep(string $step): bool
    {
        return DB::table('stp_steps')->where('step', $step)->exists();
    }

    public function findCompletedStep(string $installationId, string $siteId, string $step): ?object
    {
        return DB::table('stp_steps')
            ->where('installation_id', $installationId)
            ->where('site_id', $siteId)
            ->where('step', $step)
            ->where('stage', 'done')
            ->first();
    }

    /** @param array<string, mixed> $key */
    public function countStepsByKey(ConnectionInterface $db, array $key): int
    {
        return $db->table('stp_steps')->where($key)->count();
    }

    /** @param array<string, mixed> $row */
    public function insertStep(ConnectionInterface $db, array $row): void
    {
        $db->table('stp_steps')->insert($row);
    }

    /**
     * @param  list<string>  $siteIds
     * @return list<object>
     */
    public function findCompletedStepsForSites(
        ConnectionInterface $db,
        string $installationId,
        array $siteIds,
        string $step,
        bool $sharedLock = false,
    ): array {
        if ($siteIds === []) {
            return [];
        }
        $query = $db->table('stp_steps')->useWritePdo()
            ->where('installation_id', $installationId)
            ->whereIn('site_id', $siteIds)
            ->where('step', $step)
            ->where('stage', 'done')
            ->limit(2);

        if ($sharedLock) {
            $query->sharedLock();
        }

        return array_values($query->get(['result_refs', 'postcondition_digest'])->all());
    }
}
