<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery;

use FlexCMS\Delivery\Recovery\Data\ClosedRoute;
use FlexCMS\Delivery\Recovery\Data\EpochReservation;
use FlexCMS\Delivery\Recovery\Data\InstallationMarkerData;
use Illuminate\Database\ConnectionInterface;

final readonly class RotateRestoreEpoch
{
    public function __construct(
        private ReadInstallationMarker $readMarker = new ReadInstallationMarker(),
    ) {}

    /**
     * Rotates the restored application DB's `dlv_installations` marker to the reserved new restore epoch
     * inside a single PG transaction while keeping `stage = 'recovering'` (external traffic remains blocked),
     * clears active extension leases and old sessions/caches.
     *
     * Idempotent on retry with the SAME reservation (refuses conflicting epoch reservation).
     */
    public function apply(
        ConnectionInterface $app,
        ClosedRoute $closed,
        EpochReservation $reservation,
        ?callable $invalidateRuntimeState = null,
    ): InstallationMarkerData {
        if ($closed->unresolvedTickets !== 0) {
            throw new RecoveryException('rotate_epoch', 'unresolved_scope_tickets', 'Cannot rotate restore epoch while tickets remain unresolved.');
        }

        $marker = $app->transaction(function () use ($app, $closed, $reservation): InstallationMarkerData {
            $row = $app->table('dlv_installations')
                ->where('installation_id', $reservation->installationId)
                ->lockForUpdate()
                ->first();

            if (! is_object($row)) {
                throw new RecoveryException('rotate_epoch', 'installation_not_found', 'Installation marker not found in restored DB.');
            }

            // Already rotated on an earlier interrupted attempt: verify it matches the SAME reservation!
            if ($row->stage === 'recovering' && hash_equals((string) $row->restore_epoch, $reservation->restoreEpoch)) {
                if ((string) $row->binding_id !== $reservation->bindingId
                    || (int) $row->binding_generation !== $reservation->bindingGeneration
                    || (string) $row->account_incarnation !== $reservation->accountIncarnation) {
                    throw new RecoveryException('rotate_epoch', 'reservation_mismatch', 'Restored marker disagrees with persisted epoch reservation.');
                }

                return $this->readMarker->on($app);
            }

            // If DB already holds a different non-previous epoch, refuse silent re-minting.
            if (! hash_equals((string) $row->restore_epoch, $closed->previousRestoreEpoch)) {
                throw new RecoveryException(
                    'rotate_epoch',
                    'unexpected_existing_epoch',
                    'Restored DB holds an unexpected restore_epoch that matches neither previous nor reserved epoch.',
                );
            }

            $app->table('dlv_installations')
                ->where('installation_id', $reservation->installationId)
                ->update([
                    'binding_id' => $reservation->bindingId,
                    'binding_generation' => $reservation->bindingGeneration,
                    'account_incarnation' => $reservation->accountIncarnation,
                    'restore_epoch' => $reservation->restoreEpoch,
                    'stage' => 'recovering',
                ]);

            // Expire any in-flight extension leases from the old epoch so old workers cannot commit.
            if ($this->tableExists($app, 'ext_requests')) {
                $app->table('ext_requests')
                    ->where('installation_id', $reservation->installationId)
                    ->whereIn('stage', ['claimed', 'verified', 'prepared'])
                    ->update([
                        'lease_owner' => null,
                        'lease_until' => null,
                        'stage' => 'requested',
                    ]);
            }

            return $this->readMarker->on($app);
        });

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
