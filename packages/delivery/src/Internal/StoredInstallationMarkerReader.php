<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Internal;

use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

final readonly class StoredInstallationMarkerReader implements InstallationMarkerReader
{
    public function findInstallation(
        ConnectionInterface $db,
        ?string $profile = null,
        ?string $installationId = null,
        bool $lock = false,
        ?string $restoreEpoch = null,
        ?string $stage = null,
    ): ?object {
        $query = $db->table('dlv_installations')->useWritePdo();
        if ($profile !== null) {
            $query->where('profile', $profile);
        }
        if ($installationId !== null) {
            $query->where('installation_id', $installationId);
        }
        if ($restoreEpoch !== null) {
            $query->where('restore_epoch', $restoreEpoch);
        }
        if ($stage !== null) {
            $query->where('stage', $stage);
        }
        if ($lock) {
            $query->sharedLock();
        }

        return $query->first();
    }

    public function activeRelease(string $installationId): ?string
    {
        $release = DB::table('dlv_installations')
            ->where('installation_id', $installationId)
            ->value('active_release');

        return is_string($release) ? $release : null;
    }

    public function hasCompletedStep(string $step): bool
    {
        return DB::table('dlv_steps')->where('step', $step)->exists();
    }

    public function findCompletedStep(SiteScope $site, string $step): ?object
    {
        return DB::table('dlv_steps')
            ->where($site->key()->columns())
            ->where('step', $step)
            ->where('stage', 'done')
            ->first();
    }

    /** @param array<string, mixed> $key */
    public function findStepByKey(ConnectionInterface $db, array $key): int
    {
        return $db->table('dlv_steps')->where($key)->count();
    }

    /** @param array<string, mixed> $row */
    public function insertDoneStep(ConnectionInterface $db, array $row): void
    {
        $db->table('dlv_steps')->insert($row);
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
        $query = $db->table('dlv_steps')->useWritePdo()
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
