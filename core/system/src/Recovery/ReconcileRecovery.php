<?php

declare(strict_types=1);

namespace Flex\System\Recovery;

use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Flex\System\Recovery\Data\AuthenticatedCheckpoint;
use Flex\System\Recovery\Data\RecoveryIntent;
use Flex\System\Recovery\Data\RecoveryReport;
use Flex\System\Recovery\Data\RestoreEvidence;
use Illuminate\Database\ConnectionInterface;

final readonly class ReconcileRecovery
{
    public function __construct(
        private VerifyRestoredSet $verifyRestored = new VerifyRestoredSet,
        private RecoverRoute $recoverRoute = new RecoverRoute,
        private RotateRestoreEpoch $rotateEpoch = new RotateRestoreEpoch,
        private ReplayRestrictions $replayRestrictions = new ReplayRestrictions,
        private VerifyOutcomes $verifyOutcomes = new VerifyOutcomes,
    ) {}

    /**
     * Coordinates isolated recovery verification on Stand B:
     * 1. VerifyRestoredSet (B0, WAL boundary, V1 objects, offline manifests/tree, schema, independent control);
     * 2. RecoverRoute::retire (close 1->2, assert 0 unresolved tickets, drain 2->3);
     * 3. Reserve stable 64-hex restoreEpoch + RotateRestoreEpoch (updates sys_installations with stage='recovering');
     * 4. ReplayRestrictions (verify chain from B0/target pos through external checkpoint, apply idempotently);
     * 5. RecoverRoute::rebind (reopen 3->4 with live marker verification);
     * 6. VerifyOutcomes (GET-only reconciliation against independent receiver in e2, 0 POSTs).
     *
     * NEVER opens external traffic (`trafficAllowed` is ALWAYS `false`; opening requires `RecoveryReadiness::assess`).
     *
     * @param  array<string, callable(ConnectionInterface, RecordedRestriction): int>  $ownerHandlers
     * @param  ?callable(RecoveryIntent, Data\RouteEvidence): array{
     *     localOrderIds: list<string>,
     *     externalOrderIds: list<string>,
     *     externalEffects: int,
     *     replayedPosts: int,
     *     reconciliations: list<array<string, mixed>>
     * }  $storeVerifier
     * @param  ?callable(Data\InstallationMarkerData): void  $invalidateRuntimeState
     * @param  ?string  $interruptAt  Optional fault injection: 'before_reopen'
     */
    public function handle(
        RecoveryIntent $intent,
        RestoreEvidence $evidence,
        ConnectionInterface $restoredApp,
        DatabaseScopeControl $control,
        ConnectionInterface $controlConnection,
        AccountRef $account,
        int $expectedControlRevision,
        RestrictionJournal $journal,
        AuthenticatedCheckpoint $externalCheckpoint,
        array $ownerHandlers = [],
        ?callable $storeVerifier = null,
        ?string $newBindingId = null,
        ?string $newAccountIncarnation = null,
        ?string $explicitEpoch = null,
        ?callable $invalidateRuntimeState = null,
        ?string $interruptAt = null,
    ): RecoveryReport {
        $startedAt = microtime(true);
        $rpoWalBytes = VerifyRestoredSet::lsnDiffBytes($intent->archivedThroughLsn, $evidence->actualRestoredLsn);

        if (! $intent->isolated || ! $intent->externalTrafficDisabled || ! $intent->autoSendPaused) {
            throw new RecoveryException(
                'reconcile_recovery',
                'isolation_required',
                'Recovery reconciliation requires isolated environment with external traffic and auto-send disabled.',
            );
        }

        $restored = $this->verifyRestored->compare($intent, $evidence);
        if (! $restored->valid) {
            return new RecoveryReport(
                decision: 'BLOCKED',
                trafficAllowed: false,
                operationId: $intent->operationId,
                restored: $restored,
                closedRoute: null,
                reservation: null,
                marker: null,
                replay: null,
                route: null,
                outcomes: null,
                controlTransitions: [],
                rtoSeconds: round(microtime(true) - $startedAt, 4),
                rpoWalBytes: $rpoWalBytes,
                reasonCode: $restored->reasonCode,
            );
        }

        $closed = $this->recoverRoute->retire($control, $controlConnection, $account, $expectedControlRevision);
        $transitions = [
            ['action' => 'close', 'expectedRevision' => $expectedControlRevision, 'returnedRevision' => $closed->closingRevision, 'mode' => 'closing'],
            ['action' => 'drain', 'expectedRevision' => $closed->closingRevision, 'returnedRevision' => $closed->closedRevision, 'mode' => 'closed'],
        ];

        $reservation = $this->recoverRoute->reserveEpoch(
            reservationFile: $intent->reservationFile,
            operationId: $intent->operationId,
            installationId: $intent->installationId,
            closed: $closed,
            requiredRestrictionPosition: $externalCheckpoint->position,
            newBindingId: $newBindingId,
            newAccountIncarnation: $newAccountIncarnation,
            explicitEpoch: $explicitEpoch,
        );

        $marker = $this->rotateEpoch->apply($restoredApp, $closed, $reservation, $invalidateRuntimeState);

        $replay = $this->replayRestrictions->through(
            app: $restoredApp,
            restored: $restored,
            external: $externalCheckpoint,
            journal: $journal,
            ownerHandlers: $ownerHandlers,
            operationId: $intent->operationId,
        );

        if (! $replay->complete) {
            return new RecoveryReport(
                decision: 'BLOCKED',
                trafficAllowed: false,
                operationId: $intent->operationId,
                restored: $restored,
                closedRoute: $closed,
                reservation: $reservation,
                marker: $marker,
                replay: $replay,
                route: null,
                outcomes: null,
                controlTransitions: $transitions,
                rtoSeconds: round(microtime(true) - $startedAt, 4),
                rpoWalBytes: $rpoWalBytes,
                reasonCode: $replay->reasonCode,
            );
        }

        if ($interruptAt === 'before_reopen') {
            throw new RecoveryException(
                'reconcile_recovery',
                'interrupted_before_reopen',
                'Simulated interruption between marker epoch rotation and control reopen.',
            );
        }

        $route = $this->recoverRoute->rebind($control, $controlConnection, $restoredApp, $closed, $reservation);
        $transitions[] = [
            'action' => 'reopen',
            'expectedRevision' => $closed->closedRevision,
            'returnedRevision' => $route->controlRevision,
            'mode' => $route->mode,
        ];

        // Advance external journal epoch to e2 now that route reopened on verified checkpoint.
        $journal->advanceEpoch($intent->installationId, $reservation->restoreEpoch, $replay->toPosition, $replay->finalDigest);

        $outcomes = $this->verifyOutcomes->compare($intent, $route, $storeVerifier);
        $rtoSeconds = round(microtime(true) - $startedAt, 4);

        if (! $outcomes->reconciled) {
            return new RecoveryReport(
                decision: 'BLOCKED',
                trafficAllowed: false,
                operationId: $intent->operationId,
                restored: $restored,
                closedRoute: $closed,
                reservation: $reservation,
                marker: $marker,
                replay: $replay,
                route: $route,
                outcomes: $outcomes,
                controlTransitions: $transitions,
                rtoSeconds: $rtoSeconds,
                rpoWalBytes: $rpoWalBytes,
                reasonCode: $outcomes->reasonCode,
            );
        }

        return new RecoveryReport(
            decision: 'CONTINUE_RECONCILIATION',
            trafficAllowed: false,
            operationId: $intent->operationId,
            restored: $restored,
            closedRoute: $closed,
            reservation: $reservation,
            marker: $marker,
            replay: $replay,
            route: $route,
            outcomes: $outcomes,
            controlTransitions: $transitions,
            rtoSeconds: $rtoSeconds,
            rpoWalBytes: $rpoWalBytes,
            reasonCode: 'reconciled_pending_operator_approval',
        );
    }
}
