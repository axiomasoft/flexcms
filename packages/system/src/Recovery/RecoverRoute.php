<?php

declare(strict_types=1);

namespace FlexCMS\System\Recovery;

use Closure;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\PhysicalBinding;
use FlexCMS\Foundation\Context\Laravel\DatabaseScopeControl;
use FlexCMS\System\Recovery\Data\ClosedRoute;
use FlexCMS\System\Recovery\Data\EpochReservation;
use FlexCMS\System\Recovery\Data\RouteEvidence;
use FlexCMS\Trust\Verify\CanonicalJson;
use Illuminate\Database\ConnectionInterface;

final readonly class RecoverRoute
{
    public function __construct(
        private ReadInstallationMarker $readMarker = new ReadInstallationMarker,
    ) {}

    /**
     * Retires the active CoreX route on the independent control cluster:
     * `close(accountId, expectedRevision)` -> assert 0 unresolved tickets -> `drain(accountId, closingRev)`.
     */
    public function retire(
        DatabaseScopeControl $control,
        ConnectionInterface $controlConnection,
        AccountRef $account,
        int $expectedRevision,
    ): ClosedRoute {
        $before = $control->resolve($account);
        if ($before->mode === 'closed') {
            $unresolved = $this->countUnresolvedTickets($controlConnection, $before->deploymentId, $account->id);
            if ($unresolved > 0) {
                throw new RecoveryException('recover_route', 'unresolved_scope_tickets', "Found {$unresolved} unresolved CoreX scope tickets.");
            }

            return new ClosedRoute(
                accountId: $account->id,
                deploymentId: $before->deploymentId,
                previousBindingId: $before->bindingId,
                previousBindingGeneration: $before->bindingGeneration,
                previousAccountIncarnation: $before->accountIncarnation,
                previousRestoreEpoch: $before->restoreEpoch,
                closingRevision: max(1, $before->controlRevision - 1),
                closedRevision: $before->controlRevision,
                unresolvedTickets: 0,
            );
        }

        $closingRev = $before->mode === 'closing'
            ? $before->controlRevision
            : $control->close($account->id, $expectedRevision);

        $unresolved = $this->countUnresolvedTickets($controlConnection, $before->deploymentId, $account->id);
        if ($unresolved > 0) {
            throw new RecoveryException(
                'recover_route',
                'unresolved_scope_tickets',
                "Cannot drain route with {$unresolved} outstanding/unknown/conflicting CoreX scope tickets.",
                ['unresolvedTickets' => $unresolved],
            );
        }

        $closedRev = $control->drain($account->id, $closingRev);

        return new ClosedRoute(
            accountId: $account->id,
            deploymentId: $before->deploymentId,
            previousBindingId: $before->bindingId,
            previousBindingGeneration: $before->bindingGeneration,
            previousAccountIncarnation: $before->accountIncarnation,
            previousRestoreEpoch: $before->restoreEpoch,
            closingRevision: $closingRev,
            closedRevision: $closedRev,
            unresolvedTickets: 0,
        );
    }

    /**
     * Persists or loads a stable `EpochReservation` outside the restored DB so resuming after an interrupt
     * between `RotateRestoreEpoch` and `reopen` always reuses the same reserved 64-hex epoch.
     */
    public function reserveEpoch(
        string $reservationFile,
        string $operationId,
        string $installationId,
        ClosedRoute $closed,
        int $requiredRestrictionPosition,
        ?string $newBindingId = null,
        ?string $newAccountIncarnation = null,
        ?string $explicitEpoch = null,
    ): EpochReservation {
        if (is_file($reservationFile) && ! is_link($reservationFile)) {
            $data = json_decode((string) file_get_contents($reservationFile), true, 512, JSON_THROW_ON_ERROR);
            if (($data['operationId'] ?? null) !== $operationId || ($data['installationId'] ?? null) !== $installationId) {
                throw new RecoveryException('recover_route', 'reservation_conflict', 'Existing epoch reservation belongs to another recovery operation.');
            }

            return new EpochReservation(
                operationId: $operationId,
                installationId: $installationId,
                accountId: (string) $data['accountId'],
                deploymentId: (string) $data['deploymentId'],
                bindingId: (string) $data['bindingId'],
                bindingGeneration: (int) $data['bindingGeneration'],
                accountIncarnation: (string) $data['accountIncarnation'],
                restoreEpoch: (string) $data['restoreEpoch'],
                requiredRestrictionPosition: (int) $data['requiredRestrictionPosition'],
            );
        }

        $bindingId = $newBindingId ?? $closed->previousBindingId;
        $incarnation = $newAccountIncarnation ?? $closed->previousAccountIncarnation;
        $generation = ($bindingId !== $closed->previousBindingId || $incarnation !== $closed->previousAccountIncarnation)
            ? $closed->previousBindingGeneration + 1
            : $closed->previousBindingGeneration;

        $epoch = $explicitEpoch ?? bin2hex(random_bytes(32));
        if (! CanonicalJson::isLowerHex($epoch, 64)) {
            throw new RecoveryException('recover_route', 'invalid_restore_epoch', 'Reserved restoreEpoch must be 64 lowercase hex characters.');
        }

        $reservation = new EpochReservation(
            operationId: $operationId,
            installationId: $installationId,
            accountId: $closed->accountId,
            deploymentId: $closed->deploymentId,
            bindingId: $bindingId,
            bindingGeneration: $generation,
            accountIncarnation: $incarnation,
            restoreEpoch: $epoch,
            requiredRestrictionPosition: $requiredRestrictionPosition,
        );

        $dir = dirname($reservationFile);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $pid = getmypid();
        $tmp = $reservationFile.'.tmp.'.($pid !== false ? $pid : 0).'.'.bin2hex(random_bytes(4));
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            throw new RecoveryException('recover_route', 'reservation_write_failed', 'Unable to persist epoch reservation.');
        }
        fwrite($fp, CanonicalJson::encode([
            'operationId' => $reservation->operationId,
            'installationId' => $reservation->installationId,
            'accountId' => $reservation->accountId,
            'deploymentId' => $reservation->deploymentId,
            'bindingId' => $reservation->bindingId,
            'bindingGeneration' => $reservation->bindingGeneration,
            'accountIncarnation' => $reservation->accountIncarnation,
            'restoreEpoch' => $reservation->restoreEpoch,
            'requiredRestrictionPosition' => $reservation->requiredRestrictionPosition,
        ])."\n");
        fflush($fp);
        fsync($fp);
        fclose($fp);
        chmod($tmp, 0600);
        if (! rename($tmp, $reservationFile)) {
            @unlink($tmp);
            throw new RecoveryException('recover_route', 'reservation_rename_failed', 'Unable to commit epoch reservation.');
        }

        return $reservation;
    }

    /**
     * Rebinds the closed CoreX route on the control cluster to the verified restored physical target via `reopen()`.
     * The verification closure inspects `sys_installations` directly on `$restoredApp` without side effects.
     */
    public function rebind(
        DatabaseScopeControl $control,
        ConnectionInterface $controlConnection,
        ConnectionInterface $restoredApp,
        ClosedRoute $closed,
        EpochReservation $reservation,
    ): RouteEvidence {
        $newBinding = new PhysicalBinding(
            deploymentId: $reservation->deploymentId,
            bindingId: $reservation->bindingId,
            bindingGeneration: $reservation->bindingGeneration,
            accountIncarnation: $reservation->accountIncarnation,
            restoreEpoch: $reservation->restoreEpoch,
            mode: 'open',
            controlRevision: $closed->closedRevision + 1,
        );

        $readMarker = $this->readMarker;
        $verify = static function (PhysicalBinding $candidate) use ($readMarker, $restoredApp, $reservation): bool {
            $m = $readMarker->on($restoredApp);

            return $m->installationId === $reservation->installationId
                && $m->accountId === $reservation->accountId
                && $m->deploymentId === $candidate->deploymentId
                && $m->bindingId === $candidate->bindingId
                && $m->bindingGeneration === $candidate->bindingGeneration
                && $m->accountIncarnation === $candidate->accountIncarnation
                && hash_equals($m->restoreEpoch, $candidate->restoreEpoch)
                && $m->restrictionPosition >= $reservation->requiredRestrictionPosition;
        };

        $reopenedRev = $control->reopen($closed->accountId, $closed->closedRevision, $newBinding, $verify);

        $usedRaw = (string) $controlConnection->table('scp_routes')
            ->where('deployment_id', $reservation->deploymentId)
            ->where('account_id', $reservation->accountId)
            ->value('used_epochs');
        /** @var list<string> $usedEpochs */
        $usedEpochs = json_decode($usedRaw, true, 512, JSON_THROW_ON_ERROR);

        return new RouteEvidence(
            accountId: $reservation->accountId,
            deploymentId: $reservation->deploymentId,
            bindingId: $reservation->bindingId,
            bindingGeneration: $reservation->bindingGeneration,
            accountIncarnation: $reservation->accountIncarnation,
            restoreEpoch: $reservation->restoreEpoch,
            controlRevision: $reopenedRev,
            mode: 'open',
            usedEpochs: $usedEpochs,
        );
    }

    public function countUnresolvedTickets(ConnectionInterface $control, string $deploymentId, string $accountId): int
    {
        return $control->table('scp_tickets')
            ->where('deployment_id', $deploymentId)
            ->where('account_id', $accountId)
            ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])
            ->count();
    }
}
