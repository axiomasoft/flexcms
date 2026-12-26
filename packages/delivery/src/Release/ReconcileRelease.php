<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedFallback;
use FlexCMS\Delivery\Bootstrap\EmergencySwitch;
use FlexCMS\Delivery\Bootstrap\ReleaseLock;
use FlexCMS\Delivery\Release\Data\PointerState;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Release\Data\ReleaseReport;

final readonly class ReconcileRelease
{
    public function __construct(
        private ReleaseLock $releaseLock = new ReleaseLock,
        private CheckCompatibility $compatibility = new CheckCompatibility,
        private WriteBarrier $writeBarrier = new WriteBarrier,
        private ReleaseJournal $journal = new ReleaseJournal,
        private CurrentPointer $pointer = new CurrentPointer,
        private RefreshProcesses $refreshProcesses = new RefreshProcesses,
        private ProbeRelease $probeRelease = new ProbeRelease,
        private PlanFallback $planFallback = new PlanFallback,
    ) {}

    /**
     * Executes Stand A release transition:
     * verify pair -> prepare fallback -> pause writes -> apply compatible C3 schema -> switch current -> refresh processes -> probe -> resume.
     *
     * Never performs automatic `down`, B0 restore, or epoch rotation on failure.
     * On readiness failure, keeps the write barrier closed and returns `status = 'readiness_failed'` so the operator
     * can invoke autonomous `EmergencySwitch::restore` (or keep writes paused if incompatible).
     *
     * @param  callable(ReleaseIntent): void  $applySchema  Applies only compatible C3 schema extension
     * @param  callable(PointerState): array{cachesCleared: bool, processes: list<array{pid: int, role: string, releaseId: string}>}  $reloadProcesses
     * @param  callable(PointerState, Data\CompatibilityReport): array<string, bool>  $runProbes
     * @param  array<string, bool>  $domainChecks
     * @param  ?callable(): int  $countActiveTx
     * @param  ?callable(): int  $countActiveWorkers
     * @param  ?string  $interruptAt  Optional fault injection point: 'before_switch' | 'after_switch'
     */
    public function handle(
        ReleaseIntent $intent,
        callable $applySchema,
        callable $reloadProcesses,
        callable $runProbes,
        array $domainChecks = [],
        ?callable $countActiveTx = null,
        ?callable $countActiveWorkers = null,
        ?string $interruptAt = null,
    ): ReleaseReport {
        $loc = new InstallLocation($intent->lockDir);
        $lock = $this->releaseLock->acquire($loc, $intent->operationId);
        $phases = [];
        $pauseStart = null;

        try {
            $progress = $this->journal->read($intent->operationId, $intent->journalDir, $intent->currentLink);
            $actualPointer = $progress->actualPointer;

            $compat = $this->compatibility->assess($intent, $domainChecks);
            $phases[] = 'compatibility';
            $this->journal->record($intent, 'compatibility', [
                'compatible' => $compat->compatible,
                'reasonCode' => $compat->reasonCode,
            ]);

            if (! $compat->compatible) {
                return new ReleaseReport(
                    status: 'blocked_incompatible',
                    operationId: $intent->operationId,
                    activeReleaseId: $actualPointer->releaseId,
                    rolledBack: false,
                    compatibility: $compat,
                    pause: null,
                    pointer: $actualPointer,
                    processes: null,
                    ready: null,
                    fallback: null,
                    writePauseSeconds: 0.0,
                    reasonCode: $compat->reasonCode,
                    phases: $phases,
                );
            }

            $pauseStart = microtime(true);
            $pause = $this->writeBarrier->pause($intent, $countActiveTx, $countActiveWorkers);
            $phases[] = 'write_barrier_paused';
            $this->journal->record($intent, 'write_barrier_paused', ['paused' => $pause->paused, 'reasonCode' => $pause->reasonCode]);

            if (! $pause->paused) {
                return new ReleaseReport(
                    status: 'blocked_active_writers',
                    operationId: $intent->operationId,
                    activeReleaseId: $actualPointer->releaseId,
                    rolledBack: false,
                    compatibility: $compat,
                    pause: $pause,
                    pointer: $actualPointer,
                    processes: null,
                    ready: null,
                    fallback: null,
                    writePauseSeconds: round(microtime(true) - $pauseStart, 4),
                    reasonCode: $pause->reasonCode,
                    phases: $phases,
                );
            }

            // Prepare fallback BEFORE switching current (or reconstruct against previous tree on resume).
            $prevReal = realpath($intent->previousTreeDir);
            $previousPointer = $progress->switched
                ? new PointerState($intent->currentLink, $prevReal !== false ? $prevReal : $intent->previousTreeDir, $intent->previousReleaseId, true)
                : $actualPointer;

            $fallback = $this->planFallback->prepare(
                compat: $compat,
                currentPointer: $previousPointer,
                previousManifestPath: $intent->previousManifestPath,
                previousBaseManifestPath: $intent->previousBaseManifestPath,
                expectedTargetAfterSwitch: $intent->targetTreeDir,
                fallbackDir: $intent->fallbackDir,
                trustRoots: $intent->trustRoots,
                writeBarrierVerified: true,
                now: $intent->now,
            );
            $phases[] = 'fallback_prepared';
            $this->journal->record($intent, 'fallback_prepared', ['previousReleaseId' => $fallback->previousReleaseId]);

            // Apply C3 compatible schema extension only while write barrier is confirmed active.
            if (! $progress->switched) {
                if (! $this->writeBarrier->isPaused($intent->barrierFile)) {
                    throw new ReleaseException('write_barrier', 'barrier_not_active', 'Write barrier is not active before schema application.');
                }
                $applySchema($intent);
                $phases[] = 'schema_applied';
                $this->journal->record($intent, 'schema_applied', ['targetSchemaVersion' => $intent->targetSchemaVersion]);
            }

            if ($interruptAt === 'before_switch') {
                $this->journal->record($intent, 'interrupted_before_switch', ['pointer' => $actualPointer->releaseId]);
                throw new ReleaseException('switch', 'interrupted_before_switch', 'Release runner interrupted before switching current symlink.');
            }

            if (! $progress->switched) {
                if (! $this->writeBarrier->isPaused($intent->barrierFile)) {
                    throw new ReleaseException('write_barrier', 'barrier_not_active', 'Write barrier is not active before pointer switch.');
                }
                $this->journal->record($intent, 'switch_intended', ['targetReleaseId' => $intent->targetReleaseId]);
                $newPointer = $this->pointer->switchTo($intent->targetTreeDir, $intent->targetReleaseId, $actualPointer, $lock);
                $phases[] = 'pointer_switched';
                $this->journal->record($intent, 'pointer_switched', ['activeReleaseId' => $newPointer->releaseId]);
            } else {
                $newPointer = $actualPointer;
                $phases[] = 'pointer_already_switched';
            }

            if ($interruptAt === 'after_switch') {
                $this->journal->record($intent, 'interrupted_after_switch', ['pointer' => $newPointer->releaseId]);
                throw new ReleaseException('probe', 'interrupted_after_switch', 'Release runner interrupted after switching current symlink before readiness.');
            }

            $processes = $this->refreshProcesses->run($newPointer, $reloadProcesses);
            $phases[] = 'processes_refreshed';
            $this->journal->record($intent, 'processes_refreshed', ['refreshed' => $processes->refreshed, 'reasonCode' => $processes->reasonCode]);

            $ready = $this->probeRelease->verify($newPointer, $compat, $processes, $runProbes);
            $phases[] = 'probed';
            $this->journal->record($intent, 'probed', ['ready' => $ready->ready, 'reasonCode' => $ready->reasonCode]);

            if (! $ready->ready) {
                // Keep write barrier CLOSED! Do not open traffic.
                return new ReleaseReport(
                    status: 'readiness_failed',
                    operationId: $intent->operationId,
                    activeReleaseId: $newPointer->releaseId,
                    rolledBack: false,
                    compatibility: $compat,
                    pause: $pause,
                    pointer: $newPointer,
                    processes: $processes,
                    ready: $ready,
                    fallback: $fallback,
                    writePauseSeconds: round(microtime(true) - $pauseStart, 4),
                    reasonCode: $ready->reasonCode,
                    phases: $phases,
                );
            }

            $this->writeBarrier->resume($ready, $intent->barrierFile);
            $phases[] = 'resumed';
            $this->journal->record($intent, 'resumed', ['activeReleaseId' => $newPointer->releaseId]);

            return new ReleaseReport(
                status: 'ready',
                operationId: $intent->operationId,
                activeReleaseId: $newPointer->releaseId,
                rolledBack: false,
                compatibility: $compat,
                pause: $pause,
                pointer: $newPointer,
                processes: $processes,
                ready: $ready,
                fallback: $fallback,
                writePauseSeconds: round(microtime(true) - $pauseStart, 4),
                reasonCode: 'ready',
                phases: $phases,
            );
        } finally {
            $this->releaseLock->release($lock);
        }
    }

    /**
     * Autonomous rollback to verified N-1 release on the CURRENT database using `EmergencySwitch::restore`,
     * followed by process refresh, full readiness probes, and lifting the write barrier only on success.
     *
     * @param  callable(PointerState): array{cachesCleared: bool, processes: list<array{pid: int, role: string, releaseId: string}>}  $reloadProcesses
     * @param  callable(PointerState, Data\CompatibilityReport): array<string, bool>  $runProbes
     */
    public function rollbackWithEmergencySwitch(
        ReleaseIntent $failedIntent,
        VerifiedFallback $fallback,
        Data\CompatibilityReport $compat,
        callable $reloadProcesses,
        callable $runProbes,
        float $pauseStartedAt,
    ): ReleaseReport {
        $loc = new InstallLocation($failedIntent->lockDir);
        $lock = $this->releaseLock->acquire($loc, $failedIntent->operationId.'-rollback');
        $phases = ['rollback_start'];

        try {
            $switch = new EmergencySwitch(releaseLock: $this->releaseLock, trustRoots: $failedIntent->trustRoots);
            $pointerResult = $switch->restore(
                fallback: $fallback,
                lock: $lock,
                baseManifestPath: $failedIntent->previousBaseManifestPath,
                now: $failedIntent->now,
            );
            $restoredPointer = new PointerState(
                currentLink: $pointerResult->currentLink,
                targetPath: $pointerResult->newTarget,
                releaseId: $pointerResult->releaseId,
                exists: true,
            );
            $phases[] = 'emergency_switch_restored';
            $this->journal->record($failedIntent, 'emergency_switch_restored', ['restoredReleaseId' => $restoredPointer->releaseId]);

            $processes = $this->refreshProcesses->run($restoredPointer, $reloadProcesses);
            $phases[] = 'processes_refreshed';

            $ready = $this->probeRelease->verify($restoredPointer, $compat, $processes, $runProbes);
            $phases[] = 'probed';

            if (! $ready->ready) {
                return new ReleaseReport(
                    status: 'rollback_probe_failed',
                    operationId: $failedIntent->operationId,
                    activeReleaseId: $restoredPointer->releaseId,
                    rolledBack: true,
                    compatibility: $compat,
                    pause: null,
                    pointer: $restoredPointer,
                    processes: $processes,
                    ready: $ready,
                    fallback: $fallback,
                    writePauseSeconds: round(microtime(true) - $pauseStartedAt, 4),
                    reasonCode: $ready->reasonCode,
                    phases: $phases,
                );
            }

            $this->writeBarrier->resume($ready, $failedIntent->barrierFile);
            $phases[] = 'resumed';
            $this->journal->record($failedIntent, 'rollback_resumed', ['activeReleaseId' => $restoredPointer->releaseId]);

            return new ReleaseReport(
                status: 'rolled_back_ready',
                operationId: $failedIntent->operationId,
                activeReleaseId: $restoredPointer->releaseId,
                rolledBack: true,
                compatibility: $compat,
                pause: null,
                pointer: $restoredPointer,
                processes: $processes,
                ready: $ready,
                fallback: $fallback,
                writePauseSeconds: round(microtime(true) - $pauseStartedAt, 4),
                reasonCode: 'rolled_back_ready',
                phases: $phases,
            );
        } finally {
            $this->releaseLock->release($lock);
        }
    }
}
