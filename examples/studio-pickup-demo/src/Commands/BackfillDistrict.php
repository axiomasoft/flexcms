<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Commands;

use Examples\PickupDemo\Contracts\DistrictDirectory;
use Examples\PickupDemo\Exceptions\PickupDomainException;
use Examples\PickupDemo\Internal\PointRows;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Resumable, scope-isolated district backfill and N06 stale-district reconciler.
 *
 * - Walks PK in (id, locale) order strictly within (installation_id, site_id, locale).
 * - Writes conditional CAS updates (version = :seen AND district IS NULL) inside T03 WorkScopeRunner + DB::transaction().
 * - Persists cursor file atomically ONLY AFTER COMMIT.
 * - Sweeps from start after cursor pass to catch rows inserted behind the cursor by old N-1 writers.
 * - Detects and reconciles N06 stale districts (when N-1 changes address after backfill) without losing progress.
 */
final readonly class BackfillDistrict
{
    private DistrictBatchUpdater $updater;

    private DistrictReconciler $reconciler;

    public function __construct(
        private DatabaseManager $db,
        private PointRows $rows,
        private DistrictDirectory $directory,
    ) {
        $this->updater = new DistrictBatchUpdater($this->db, $this->rows);
        $this->reconciler = new DistrictReconciler($this->db, $this->rows, $this->directory);
    }

    public function handle(ExecutionContext $scope, Principal $viewer, DistrictBatch $batch): BatchResult
    {
        $this->assertAuthorized($scope, $viewer);

        $dirDigest = $this->directory->digest();
        $batchSize = max(1, min(10000, $batch->batchSize));

        $afterId = $batch->afterId;
        $afterLocale = $batch->afterLocale;

        if ($batch->cursorFile !== null && is_file($batch->cursorFile)) {
            $cursor = $this->updater->readCursorFile($batch->cursorFile, $scope, $dirDigest, $batch->rulesVersion);
            if ($afterId === null && $afterLocale === null) {
                $afterId = $cursor['lastId'];
                $afterLocale = $cursor['lastLocale'];
            }
        }

        $inspected = 0;
        $updated = 0;
        $conflicts = 0;
        /** @var array<string, array{id: string, locale: string, version: int, status: string, reason: string, candidates?: list<string>}> $disputedByKey */
        $disputedByKey = [];
        /** @var list<array{id: string, locale: string, seenVersion: int, currentVersion: ?int, outcome: string, district: ?string}> $conflictDetails */
        $conflictDetails = [];
        $lastId = $afterId;
        $lastLocale = $afterLocale;
        $paused = false;
        $batchesCommitted = 0;
        $sweepPerformed = false;

        $runPass = function (?string $startId, ?string $startLocale, bool $respectStopLimit) use (
            $scope,
            $batch,
            $batchSize,
            $dirDigest,
            &$inspected,
            &$updated,
            &$conflicts,
            &$disputedByKey,
            &$conflictDetails,
            &$lastId,
            &$lastLocale,
            &$paused,
            &$batchesCommitted,
        ): void {
            $cursorId = $startId;
            $cursorLocale = $startLocale;
            $passBatchNum = 0;

            while (true) {
                $limit = $batchSize;
                if ($respectStopLimit && $batch->stopAfterProcessed !== null) {
                    $remainingAllowance = $batch->stopAfterProcessed - $inspected;
                    if ($remainingAllowance <= 0) {
                        $paused = true;
                        break;
                    }
                    $limit = min($limit, $remainingAllowance);
                }

                $candidates = $this->updater->fetchNullBatch($scope, $cursorId, $cursorLocale, $limit);
                if ($candidates === []) {
                    break;
                }

                $passBatchNum++;
                $toWrite = [];
                $batchLastId = $cursorId;
                $batchLastLocale = $cursorLocale;

                foreach ($candidates as $row) {
                    $inspected++;
                    $batchLastId = $row['id'];
                    $batchLastLocale = $row['locale'];

                    $res = $this->directory->resolve($row['city_id'], $row['address'], $row['provider'], $row['point_code']);
                    if (! $res->isResolved()) {
                        $entry = [
                            'id' => $row['id'],
                            'locale' => $row['locale'],
                            'version' => $row['version'],
                            'status' => $res->status,
                            'reason' => $res->reason ?? $res->status,
                        ];
                        if ($res->candidates !== []) {
                            $entry['candidates'] = $res->candidates;
                        }
                        $disputedByKey[$row['id'].'|'.$row['locale']] = $entry;

                        continue;
                    }

                    $toWrite[] = [
                        'id' => $row['id'],
                        'locale' => $row['locale'],
                        'seen_version' => $row['version'],
                        'district' => (string) $res->district,
                        'source_digest' => PointRows::sourceDigest($row['city_id'], $row['address'], $row['provider'], $row['point_code']),
                    ];
                }

                if ($batch->beforeCasHook instanceof \Closure) {
                    ($batch->beforeCasHook)($candidates, $passBatchNum);
                }

                $committedRows = [];
                if ($toWrite !== []) {
                    $txResult = $this->rows->runScopedWrite($scope, function (Connection $db) use ($scope, $toWrite): array {
                        $applied = $this->updater->executeBulkCasUpdate($db, $scope, $toWrite);

                        $stateRows = [];
                        $missed = [];
                        foreach ($toWrite as $item) {
                            $key = $item['id'].'|'.$item['locale'];
                            if (isset($applied[$key])) {
                                $stateRows[] = [
                                    'id' => $item['id'],
                                    'locale' => $item['locale'],
                                    'origin' => 'backfill',
                                    'source_digest' => $item['source_digest'],
                                    'recorded_version' => $applied[$key]['version'],
                                ];
                            } else {
                                $missed[] = $item;
                            }
                        }

                        if ($stateRows !== []) {
                            $this->updater->executeBulkUpsertDistrictState($db, $scope, $stateRows);
                        }

                        return [
                            'applied' => $applied,
                            'conflicts' => $missed !== [] ? $this->updater->diagnoseConflicts($db, $scope, $missed) : [],
                        ];
                    });

                    $batchesCommitted++;
                    $committedRows = $txResult['applied'];
                    $updated += count($committedRows);

                    foreach ($txResult['conflicts'] as $conflict) {
                        $conflicts++;
                        $conflictDetails[] = $conflict;
                    }

                    if ($batch->afterCommitBeforeCursorHook instanceof \Closure) {
                        ($batch->afterCommitBeforeCursorHook)($passBatchNum, array_values($committedRows));
                    }
                }

                $cursorId = $batchLastId;
                $cursorLocale = $batchLastLocale;
                $lastId = $batchLastId;
                $lastLocale = $batchLastLocale;

                if ($batch->cursorFile !== null) {
                    $this->updater->writeCursorAtomic($batch->cursorFile, $scope, $dirDigest, $batch->rulesVersion, $lastId, $lastLocale, $inspected);
                }

                unset($candidates, $toWrite, $committedRows);

                if ($respectStopLimit && $batch->stopAfterProcessed !== null && $inspected >= $batch->stopAfterProcessed) {
                    $paused = true;
                    break;
                }
            }
        };

        $runPass($afterId, $afterLocale, respectStopLimit: true);

        if (! $paused && $batch->sweepNullsFromStart) {
            $sweepPerformed = true;
            $runPass(null, null, respectStopLimit: false);
        }

        $publicConflictDetails = [];
        foreach ($conflictDetails as $detail) {
            $id = is_string($detail['id'] ?? null) ? $detail['id'] : '';
            $locale = is_string($detail['locale'] ?? null) ? $detail['locale'] : '';
            $seenVersion = is_int($detail['seenVersion'] ?? null) ? $detail['seenVersion'] : 0;
            $currentVersion = is_int($detail['currentVersion'] ?? null) ? $detail['currentVersion'] : null;
            $outcome = is_string($detail['outcome'] ?? null) ? $detail['outcome'] : '';
            $district = is_string($detail['district'] ?? null) ? $detail['district'] : null;
            $publicConflictDetails[] = [
                'id' => $id,
                'locale' => $locale,
                'seenVersion' => $seenVersion,
                'currentVersion' => $currentVersion,
                'outcome' => $outcome,
                'district' => $district,
            ];
        }

        return new BatchResult(
            inspected: $inspected,
            updated: $updated,
            conflicts: $conflicts,
            disputed: array_values($disputedByKey),
            conflictDetails: $publicConflictDetails,
            lastId: $lastId,
            lastLocale: $lastLocale,
            paused: $paused,
            sweepPerformed: $sweepPerformed,
            batchesCommitted: $batchesCommitted,
            remainingNullCount: $this->updater->countNullDistricts($scope),
            directoryDigest: $dirDigest,
        );
    }

    /**
     * N06 reconciliation pass: compares derived district values against atomic provenance
     * in `cst_pickup_district_state` without losing backfill progress on unchanged rows.
     */
    public function reconcile(
        ExecutionContext $scope,
        Principal $viewer,
        ?string $ledgerFile = null,
        bool $remediateStale = false,
        int $batchSize = 5000,
    ): ReconcileResult {
        $this->assertAuthorized($scope, $viewer);

        return $this->reconciler->reconcile($scope, $remediateStale, $batchSize);
    }

    /**
     * Gate before any future `ALTER COLUMN district SET NOT NULL` release.
     * Refuses tightening while any NULL/blank row, disputed/stale item, or active N-1 writer remains.
     *
     * @return array{ready: bool, totalRows: int, nullCount: int, blankCount: int, valuesDigest: string}
     */
    public function assertReadyForTightening(
        ExecutionContext $scope,
        Principal $viewer,
        bool $oldWritersStopped,
        ?ReconcileResult $reconcile = null,
    ): array {
        $this->assertAuthorized($scope, $viewer);
        $stats = $this->updater->computeScopeDigest($scope);

        $reasons = [];
        if (! $oldWritersStopped) {
            $reasons[] = 'rollback_window_open_old_writers_active';
        }
        if ($stats['nullCount'] > 0) {
            $reasons[] = "null_districts_remaining:{$stats['nullCount']}";
        }
        if ($stats['blankCount'] > 0) {
            $reasons[] = "blank_districts_remaining:{$stats['blankCount']}";
        }
        if ($reconcile instanceof ReconcileResult && ! $reconcile->isClean()) {
            if ($reconcile->staleDetected !== []) {
                $reasons[] = 'stale_districts_unresolved:'.count($reconcile->staleDetected);
            }
            if ($reconcile->manualReviewRequired !== []) {
                $reasons[] = 'manual_reviews_pending:'.count($reconcile->manualReviewRequired);
            }
            if ($reconcile->disputed !== []) {
                $reasons[] = 'disputed_rows_remaining:'.count($reconcile->disputed);
            }
        }

        if ($reasons !== []) {
            throw new PickupDomainException(
                'tightening_blocked',
                'Cannot tighten cst_pickup_points.district to NOT NULL: '.implode(', ', $reasons),
                409,
                [
                    'reasons' => $reasons,
                    'stats' => $stats,
                ],
            );
        }

        return [
            'ready' => true,
            'totalRows' => $stats['totalRows'],
            'nullCount' => $stats['nullCount'],
            'blankCount' => $stats['blankCount'],
            'valuesDigest' => $stats['valuesDigest'],
        ];
    }

    /**
     * Computes deterministic row count, NULL count, blank count, and normalized values digest
     * across all rows in ExecutionContext (for comparing clean v2 vs upgraded v1->v2 and before/after repeat).
     *
     * @return array{totalRows: int, nullCount: int, blankCount: int, valuesDigest: string}
     */
    public function computeScopeDigest(ExecutionContext $scope): array
    {
        return $this->updater->computeScopeDigest($scope);
    }

    public function countNullDistricts(ExecutionContext $scope): int
    {
        return $this->updater->countNullDistricts($scope);
    }

    private function assertAuthorized(ExecutionContext $scope, Principal $viewer): void
    {
        if (! app()->bound(ExecutionContext::class) || ! app(ExecutionContext::class)->equals($scope)) {
            throw new \RuntimeException('hidden', 404);
        }
        if ($viewer instanceof GuestPrincipal || ! app()->bound(ExecutionContext::class)) {
            throw new \RuntimeException('forbidden', 403);
        }
        if (! $viewer->equals(Principal::authenticated($scope))) {
            throw new \RuntimeException('principal', 403);
        }
    }
}
