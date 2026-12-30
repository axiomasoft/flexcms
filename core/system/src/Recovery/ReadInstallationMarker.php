<?php

declare(strict_types=1);

namespace FlexCMS\System\Recovery;

use FlexCMS\System\Recovery\Data\InstallationMarkerData;
use Illuminate\Database\ConnectionInterface;

final readonly class ReadInstallationMarker
{
    /**
     * Narrow read-only marker reader on a live write PDO connection.
     * Never uses default DB, control connection, SiteScope, cache, or auto-init.
     */
    public function on(ConnectionInterface $connection): InstallationMarkerData
    {
        $rows = $connection->table('sys_installations')->useWritePdo()->limit(2)->get();
        if ($rows->count() !== 1) {
            throw new RecoveryException(
                'marker',
                'invalid_installation_marker_count',
                'Expected exactly one sys_installations row, found '.$rows->count().'.',
            );
        }

        $row = $rows->first();
        if (! is_object($row)
            || ! is_string($row->installation_id ?? null) || $row->installation_id === ''
            || ! is_string($row->deployment_id ?? null) || $row->deployment_id === ''
            || ! is_string($row->account_id ?? null) || $row->account_id === ''
            || ! is_string($row->binding_id ?? null) || $row->binding_id === ''
            || ! is_string($row->account_incarnation ?? null) || $row->account_incarnation === ''
            || ! is_string($row->restore_epoch ?? null) || preg_match('/^[0-9a-f]{64}$/', $row->restore_epoch) !== 1
            || ! is_string($row->edition ?? ($row->profile ?? null))
            || ! is_string($row->stage ?? null)
            || ! is_numeric($row->binding_generation ?? null)
            || ! is_numeric($row->restriction_position ?? null)) {
            throw new RecoveryException('marker', 'corrupt_installation_marker', 'Installation marker fields are invalid.');
        }

        return new InstallationMarkerData(
            installationId: $row->installation_id,
            deploymentId: $row->deployment_id,
            accountId: $row->account_id,
            bindingId: $row->binding_id,
            bindingGeneration: (int) $row->binding_generation,
            accountIncarnation: $row->account_incarnation,
            restoreEpoch: $row->restore_epoch,
            profile: is_string($row->edition ?? null) ? $row->edition : (is_string($row->profile ?? null) ? $row->profile : ''),
            stage: $row->stage,
            restrictionPosition: (int) $row->restriction_position,
            restrictionDigest: is_string($row->restriction_digest ?? null) ? $row->restriction_digest : null,
        );
    }
}
