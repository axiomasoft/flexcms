<?php

declare(strict_types=1);

namespace Flex\System\Recovery;

use Flex\Setup\Data\DeploymentOptions;
use Flex\Setup\Host;
use Flex\System\Recovery\Data\ClosedRoute;
use Flex\System\Recovery\Data\EpochReservation;
use Flex\System\Recovery\Data\InstallationMarkerData;
use Illuminate\Database\ConnectionInterface;

final readonly class RotateRestoreEpoch
{
    public function __construct(
        private ReadInstallationMarker $readMarker = new ReadInstallationMarker,
        private DeploymentOptions $deployment = new DeploymentOptions,
    ) {}

    /**
     * Rotates the restored application DB's `sys_installations` marker to the reserved new restore epoch
     * inside a single PG transaction while keeping `stage = 'recovering'` (external traffic remains blocked),
     * clears active extension leases and old sessions/caches.
     *
     * Idempotent on retry with the SAME reservation (refuses conflicting epoch reservation).
     *
     * @param  (callable(InstallationMarkerData): void)|null  $invalidateRuntimeState
     */
    public function apply(
        ConnectionInterface $app,
        ClosedRoute $closed,
        EpochReservation $reservation,
        ?callable $invalidateRuntimeState = null,
        ?string $privateDir = null,
    ): InstallationMarkerData {
        if ($closed->unresolvedTickets !== 0) {
            throw new RecoveryException('rotate_epoch', 'unresolved_scope_tickets', 'Cannot rotate restore epoch while tickets remain unresolved.');
        }

        $marker = $app->transaction(function () use ($app, $closed, $reservation): InstallationMarkerData {
            $row = $app->table('sys_installations')
                ->where('installation_id', $reservation->installationId)
                ->lockForUpdate()
                ->first();

            if (! is_object($row)) {
                throw new RecoveryException('rotate_epoch', 'installation_not_found', 'Installation marker not found in restored DB.');
            }

            $restoreEpoch = is_string($row->restore_epoch ?? null) ? $row->restore_epoch : '';
            $bindingId = is_string($row->binding_id ?? null) ? $row->binding_id : '';
            $bindingGen = is_numeric($row->binding_generation ?? null) ? (int) $row->binding_generation : -1;
            $accountInc = is_string($row->account_incarnation ?? null) ? $row->account_incarnation : '';

            // Already rotated on an earlier interrupted attempt: verify it matches the SAME reservation!
            if ($row->stage === 'recovering' && hash_equals($restoreEpoch, $reservation->restoreEpoch)) {
                if ($bindingId !== $reservation->bindingId
                    || $bindingGen !== $reservation->bindingGeneration
                    || $accountInc !== $reservation->accountIncarnation) {
                    throw new RecoveryException('rotate_epoch', 'reservation_mismatch', 'Restored marker disagrees with persisted epoch reservation.');
                }

                return $this->readMarker->on($app);
            }

            // If DB already holds a different non-previous epoch, refuse silent re-minting.
            if (! hash_equals($restoreEpoch, $closed->previousRestoreEpoch)) {
                throw new RecoveryException(
                    'rotate_epoch',
                    'unexpected_existing_epoch',
                    'Restored DB holds an unexpected restore_epoch that matches neither previous nor reserved epoch.',
                );
            }

            $app->table('sys_installations')
                ->where('installation_id', $reservation->installationId)
                ->update([
                    'binding_id' => $reservation->bindingId,
                    'binding_generation' => $reservation->bindingGeneration,
                    'account_incarnation' => $reservation->accountIncarnation,
                    'restore_epoch' => $reservation->restoreEpoch,
                    'stage' => 'recovering',
                ]);

            // Expire any in-flight extension leases from the old epoch so old workers cannot commit.
            if ($this->tableExists($app, 'ext_requests') && app()->bound('flexcms.recovery.extension_grants')) {
                app('flexcms.recovery.extension_grants')->expireInFlightRequests($app, $reservation->installationId);
            }

            return $this->readMarker->on($app);
        });

        $targetPrivateDir = $privateDir;
        if ($targetPrivateDir === null) {
            $topologyPath = $this->deployment->topologyPath;
            if ($topologyPath !== null) {
                $candidate = dirname($topologyPath);
                if (is_dir($candidate) && (is_file($candidate.'/host.json') || is_file($candidate.'/topology.json'))) {
                    $targetPrivateDir = $candidate;
                }
            }
        }
        Host::syncRestoreEpoch($marker->restoreEpoch, $targetPrivateDir);

        if ($invalidateRuntimeState !== null) {
            $invalidateRuntimeState($marker);
        }

        return $marker;
    }

    private function tableExists(ConnectionInterface $app, string $table): bool
    {
        $row = $app->selectOne('SELECT to_regclass(?) AS reg', ['public.'.$table], false);

        return is_object($row) && is_string($row->reg ?? null) && $row->reg !== '';
    }
}
