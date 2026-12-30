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
        $now = now();

        return $app->table('ext_scope_grants')
            ->where('installation_id', $installationId)
            ->where('scope_type', 'site')
            ->where('scope_id', $siteId)
            ->where('package_id', $packageId)
            ->whereNull('revoked_at')
            ->update([
                'enabled' => false,
                'disabled_at' => $now,
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);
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
