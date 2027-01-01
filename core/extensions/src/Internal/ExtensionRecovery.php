<?php

declare(strict_types=1);

namespace Flex\Extensions\Internal;

use Flex\Foundation\Recovery\Contracts\RestoreEpochListener;
use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final readonly class ExtensionRecovery implements RestoreEpochListener, RestrictionOwner
{
    public function owner(): string
    {
        return 'extensions';
    }

    public function replay(ConnectionInterface $connection, RecordedRestriction $record): int
    {
        if ($record->siteId === null || $record->siteId === '' || $record->objectRef === '') {
            throw new InvalidArgumentException('Extension restrictions require a site and package.');
        }

        $now = now();

        return $connection->table('ext_scope_grants')
            ->where('installation_id', $record->installationId)
            ->where('scope_type', 'site')
            ->where('scope_id', $record->siteId)
            ->where('package_id', $record->objectRef)
            ->whereNull('revoked_at')
            ->update([
                'enabled' => false,
                'disabled_at' => $now,
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function onRestore(ConnectionInterface $connection, string $installationId): void
    {
        // A restore can predate installation of the extensions module.
        $table = $connection->selectOne("SELECT pg_catalog.to_regclass('ext_requests') AS name", [], false);
        if (! is_object($table) || ! is_string($table->name ?? null)) {
            return;
        }
        $connection->table('ext_requests')
            ->where('installation_id', $installationId)
            ->whereIn('stage', ['claimed', 'verified', 'prepared'])
            ->update([
                'lease_owner' => null,
                'lease_until' => null,
                'stage' => 'requested',
            ]);
    }
}
