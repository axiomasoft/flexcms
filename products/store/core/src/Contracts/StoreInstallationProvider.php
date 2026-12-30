<?php

declare(strict_types=1);

namespace FlexStore\Core\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Abstraction for reading installation identity, restore epoch, and completed provisioning steps.
 * Standalone default reads from config/context; cms-bridge adapts FlexCMS\System\Contracts\InstallationMarkerReader.
 */
interface StoreInstallationProvider
{
    /** @return object{installation_id: string, restore_epoch: string}|null */
    public function findInstallation(ConnectionInterface $db, ?string $installationId = null, bool $lock = false): ?object;

    /** @return object{result_refs: string, postcondition_digest: string}|null */
    public function findCompletedStep(ExecutionContext $context, string $step): ?object;

    /**
     * @param  list<string>  $siteIds
     * @return list<object{result_refs: string, postcondition_digest: string}>
     */
    public function findCompletedStepsForSites(
        ConnectionInterface $db,
        string $installationId,
        array $siteIds,
        string $step,
        bool $sharedLock = false,
    ): array;
}
