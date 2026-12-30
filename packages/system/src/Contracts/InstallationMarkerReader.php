<?php

declare(strict_types=1);

namespace FlexCMS\System\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Public read/record contract over System-owned `sys_installations` and Setup-owned `stp_steps`
 * tables, preventing cross-package direct SQL from Extensions and Storefront.
 */
interface InstallationMarkerReader
{
    public function findInstallation(
        ConnectionInterface $db,
        ?string $profile = null,
        ?string $installationId = null,
        bool $lock = false,
        ?string $restoreEpoch = null,
        ?string $stage = null,
    ): ?object;

    public function activeRelease(string $installationId): ?string;

    public function hasCompletedStep(string $step): bool;

    public function findCompletedStep(ExecutionContext $site, string $step): ?object;

    /** @param array<string, mixed> $key */
    public function findStepByKey(ConnectionInterface $db, array $key): int;

    /** @param array<string, mixed> $row */
    public function insertDoneStep(ConnectionInterface $db, array $row): void;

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
    ): array;
}
