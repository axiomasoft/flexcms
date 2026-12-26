<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Internal;

use FlexCMS\Extensions\Contracts\ExtensionGrantRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class StoredExtensionGrantRepository implements ExtensionGrantRepository
{
    public function revokeSitePackageGrant(
        ConnectionInterface $app,
        string $installationId,
        string $siteId,
        string $packageId,
    ): int {
        return $app->table('ext_site_grants')
            ->where('installation_id', $installationId)
            ->where('site_id', $siteId)
            ->where('package_id', $packageId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    public function expireInFlightRequests(
        ConnectionInterface $app,
        string $installationId,
    ): int {
        return $app->table('ext_requests')
            ->where('installation_id', $installationId)
            ->whereIn('stage', ['claimed', 'verified', 'prepared'])
            ->update([
                'lease_owner' => null,
                'lease_until' => null,
                'stage' => 'requested',
            ]);
    }
}
