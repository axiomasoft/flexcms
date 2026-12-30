<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Contracts;

use Illuminate\Database\ConnectionInterface;

/**
 * Public repository contract over `ext_scope_grants` and `ext_requests`,
 * preventing cross-package direct SQL from Delivery recovery handlers.
 */
interface ExtensionGrantRepository
{
    public function revokeSitePackageGrant(
        ConnectionInterface $app,
        string $installationId,
        string $siteId,
        string $packageId,
    ): int;

    public function expireInFlightRequests(
        ConnectionInterface $app,
        string $installationId,
    ): int;
}
