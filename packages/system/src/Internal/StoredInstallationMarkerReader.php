<?php

declare(strict_types=1);

namespace FlexCMS\System\Internal;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Setup\SetupStepRepository;
use FlexCMS\System\Contracts\InstallationMarkerReader;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

final readonly class StoredInstallationMarkerReader implements InstallationMarkerReader
{
    public function __construct(
        private SetupStepRepository $steps = new SetupStepRepository,
    ) {}

    public function findInstallation(
        ConnectionInterface $db,
        ?string $profile = null,
        ?string $installationId = null,
        bool $lock = false,
        ?string $restoreEpoch = null,
        ?string $stage = null,
    ): ?object {
        $query = $db->table('sys_installations')->useWritePdo();
        if ($profile !== null) {
            $query->where('edition', $profile);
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
        $release = DB::table('sys_installations')
            ->where('installation_id', $installationId)
            ->value('active_release');

        return is_string($release) ? $release : null;
    }

    public function hasCompletedStep(string $step): bool
    {
        return $this->steps->hasCompletedStep($step);
    }

    public function findCompletedStep(ExecutionContext $site, string $step): ?object
    {
        return $this->steps->findCompletedStep($site->installationId, $site->scope->scopeId, $step);
    }

    /** @param array<string, mixed> $key */
    public function findStepByKey(ConnectionInterface $db, array $key): int
    {
        return $this->steps->countStepsByKey($db, $key);
    }

    /** @param array<string, mixed> $row */
    public function insertDoneStep(ConnectionInterface $db, array $row): void
    {
        $this->steps->insertStep($db, $row);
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
        return $this->steps->findCompletedStepsForSites($db, $installationId, $siteIds, $step, $sharedLock);
    }
}
