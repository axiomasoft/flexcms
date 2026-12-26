<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Contracts;

use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;

/**
 * Public read/record contract over Delivery-owned `dlv_installations` and `dlv_steps`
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

    public function findCompletedStep(SiteScope $site, string $step): ?object;

    public function findStepByKey(ConnectionInterface $db, array $key): int;

    public function insertDoneStep(ConnectionInterface $db, array $row): void;

    /** @return list<object> */
    public function findCompletedStepsForSites(
        ConnectionInterface $db,
        string $installationId,
        array $siteIds,
        string $step,
        bool $sharedLock = false,
    ): array;
}
