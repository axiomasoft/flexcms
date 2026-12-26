<?php

declare(strict_types=1);

namespace Studio\Pickup\Commands;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Studio\Pickup\Contracts\DistrictDirectory;
use Studio\Pickup\Contracts\DistrictResolution;
use Studio\Pickup\Exceptions\PickupDomainException;
use Studio\Pickup\Internal\PointRows;
use Studio\Pickup\PickupModule;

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
    public function __construct(
        private DatabaseManager $db,
        private PointRows $rows,
        private DistrictDirectory $directory,
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, DistrictBatch $batch): BatchResult
    {
        $this->assertAuthorized($scope, $viewer);

        $dirDigest = $this->directory->digest();
        $batchSize = max(1, min(10000, $batch->batchSize));

        $afterId = $batch->afterId;
        $afterLocale = $batch->afterLocale;

        // Validate and load existing cursor file if present and no explicit override given
        if ($batch->cursorFile !== null && is_file($batch->cursorFile)) {
            $cursor = $this->readCursorFile($batch->cursorFile, $scope, $dirDigest, $batch->rulesVersion);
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

                $candidates = $this->fetchNullBatch($scope, $cursorId, $cursorLocale, $limit);
                if ($candidates === []) {
                    break;
                }

                ++$passBatchNum;
                $toWrite = [];
                $batchLastId = $cursorId;
                $batchLastLocale = $cursorLocale;

                foreach ($candidates as $row) {
                    ++$inspected;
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

                if ($batch->beforeCasHook !== null) {
                    ($batch->beforeCasHook)($candidates, $passBatchNum);
                }

                $committedRows = [];
                if ($toWrite !== []) {
                    $txResult = $this->rows->runScopedWrite($scope, function (Connection $db) use ($scope, $toWrite): array {
                        $applied = $this->executeBulkCasUpdate($db, $scope, $toWrite);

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
                            $this->executeBulkUpsertDistrictState($db, $scope, $stateRows);
                        }

                        $resolvedConflicts = [];
                        if ($missed !== []) {
                            $resolvedConflicts = $this->diagnoseConflicts($db, $scope, $missed);
                        }

                        return [
                            'applied' => $applied,
                            'conflicts' => $resolvedConflicts,
                        ];
                    });

                    ++$batchesCommitted;
                    $committedRows = $txResult['applied'];
                    $updated += count($committedRows);

                    foreach ($txResult['conflicts'] as $conflict) {
                        ++$conflicts;
                        $conflictDetails[] = $conflict;
                    }

                    if ($batch->afterCommitBeforeCursorHook !== null) {
                        ($batch->afterCommitBeforeCursorHook)($passBatchNum, array_values($committedRows));
                    }
                }

                $cursorId = $batchLastId;
                $cursorLocale = $batchLastLocale;
                $lastId = $batchLastId;
                $lastLocale = $batchLastLocale;

                // Persist cursor strictly AFTER COMMIT
                if ($batch->cursorFile !== null) {
                    $this->writeCursorAtomic($batch->cursorFile, $scope, $dirDigest, $batch->rulesVersion, $lastId, $lastLocale, $inspected);
                }

                unset($candidates, $toWrite, $committedRows);

                if ($respectStopLimit && $batch->stopAfterProcessed !== null && $inspected >= $batch->stopAfterProcessed) {
                    $paused = true;
                    break;
                }
            }
        };

        // Pass 1: resume or run from cursor
        $runPass($afterId, $afterLocale, respectStopLimit: true);

        // Pass 2: mandatory full sweep from start if not paused (catches rows inserted behind cursor by N-1!)
        if (! $paused && $batch->sweepNullsFromStart) {
            $sweepPerformed = true;
            $runPass(null, null, respectStopLimit: false);
        }

        $remainingNull = $this->countNullDistricts($scope);

        return new BatchResult(
            inspected: $inspected,
            updated: $updated,
            conflicts: $conflicts,
            disputed: array_values($disputedByKey),
            conflictDetails: $conflictDetails,
            lastId: $lastId,
            lastLocale: $lastLocale,
            paused: $paused,
            sweepPerformed: $sweepPerformed,
            batchesCommitted: $batchesCommitted,
            remainingNullCount: $remainingNull,
            directoryDigest: $dirDigest,
        );
    }

    /**
     * N06 reconciliation pass: compares derived district values against atomic provenance
     * in `cst_pickup_district_state` without losing backfill progress on unchanged rows.
     *
     * Fail-closed rule:
     * - ONLY rows with atomic `origin = 'backfill'` are eligible for automatic remediation.
     * - Rows with `origin = 'manual'` or missing/unknown provenance (`origin IS NULL`) or untracked
     *   in-place district mutations are NEVER auto-overwritten; ambiguous cases route to `manualReviewRequired`.
     */
    public function reconcile(
        SiteScope $scope,
        Viewer $viewer,
        ?string $ledgerFile = null,
        bool $remediateStale = false,
        int $batchSize = 5000,
    ): ReconcileResult {
        $this->assertAuthorized($scope, $viewer);
        $db = $this->db->connection($this->rows->connectionName());

        $totalScanned = 0;
        $unchangedVerified = 0;
        $preservedManual = 0;
        $remediated = 0;
        $remediatedToNull = 0;
        $nullRemaining = 0;
        $staleDetected = [];
        $manualReviewRequired = [];
        $disputed = [];

        $cursorId = null;
        $cursorLocale = null;

        while (true) {
            $rows = $this->fetchAllBatchWithState($db, $scope, $cursorId, $cursorLocale, $batchSize);
            if ($rows === []) {
                break;
            }

            $staleUpdates = [];
            $staleNullResets = [];

            foreach ($rows as $row) {
                ++$totalScanned;
                $cursorId = $row['id'];
                $cursorLocale = $row['locale'];
                $currentDigest = PointRows::sourceDigest($row['city_id'], $row['address'], $row['provider'], $row['point_code']);
                $entryOrigin = $row['state_origin'];
                $entryDigest = $row['state_source_digest'];
                $entryRecordedVersion = $row['state_recorded_version'];

                if ($row['district'] === null) {
                    ++$nullRemaining;
                    $res = $this->directory->resolve($row['city_id'], $row['address'], $row['provider'], $row['point_code']);
                    $disputed[] = [
                        'id' => $row['id'],
                        'locale' => $row['locale'],
                        'version' => $row['version'],
                        'reason' => $res->isResolved() ? 'unfilled_null' : ($res->reason ?? $res->status),
                    ];
                    continue;
                }

                if ($entryOrigin === 'manual') {
                    if ($entryDigest !== null && hash_equals($entryDigest, $currentDigest)) {
                        ++$preservedManual;
                    } else {
                        // Manual district is NEVER auto-deleted or auto-overwritten on address change!
                        $manualReviewRequired[] = [
                            'id' => $row['id'],
                            'locale' => $row['locale'],
                            'version' => $row['version'],
                            'manualDistrict' => $row['district'],
                            'oldSourceDigest' => (string) ($entryDigest ?? ''),
                            'newSourceDigest' => $currentDigest,
                            'reason' => 'manual_district_source_changed',
                        ];
                    }
                    continue;
                }

                // Fail-closed: any non-null district without verified `origin = 'backfill'` MUST NOT be auto-overwritten!
                if ($entryOrigin !== 'backfill' || $entryDigest === null) {
                    $manualReviewRequired[] = [
                        'id' => $row['id'],
                        'locale' => $row['locale'],
                        'version' => $row['version'],
                        'manualDistrict' => $row['district'],
                        'oldSourceDigest' => (string) ($entryDigest ?? ''),
                        'newSourceDigest' => $currentDigest,
                        'reason' => 'unverified_district_origin',
                    ];
                    continue;
                }

                $expected = $this->directory->resolve($row['city_id'], $row['address'], $row['provider'], $row['point_code']);
                $sourceChanged = ! hash_equals($entryDigest, $currentDigest);
                $districtMismatch = $expected->isResolved() && $row['district'] !== $expected->district;

                // Fail-closed: if source did NOT change, yet version diverged from recorded backfill version and district differs,
                // an untracked external edit modified district directly -> require manual review rather than overwriting!
                if (! $sourceChanged && $districtMismatch && $entryRecordedVersion !== null && $row['version'] !== $entryRecordedVersion) {
                    $manualReviewRequired[] = [
                        'id' => $row['id'],
                        'locale' => $row['locale'],
                        'version' => $row['version'],
                        'manualDistrict' => $row['district'],
                        'oldSourceDigest' => $entryDigest,
                        'newSourceDigest' => $currentDigest,
                        'reason' => 'untracked_district_modification',
                    ];
                    continue;
                }

                if (! $sourceChanged && ! $districtMismatch) {
                    ++$unchangedVerified;
                    continue;
                }

                $staleItem = [
                    'id' => $row['id'],
                    'locale' => $row['locale'],
                    'version' => $row['version'],
                    'oldDistrict' => $row['district'],
                    'expectedDistrict' => $expected->isResolved() ? $expected->district : null,
                    'oldSourceDigest' => $entryDigest,
                    'newSourceDigest' => $currentDigest,
                    'reason' => $expected->isResolved() ? 'stale_district_after_source_change' : ($expected->reason ?? 'stale_district_now_unresolved'),
                ];
                $staleDetected[] = $staleItem;

                if ($remediateStale) {
                    if ($expected->isResolved()) {
                        $staleUpdates[] = [
                            'id' => $row['id'],
                            'locale' => $row['locale'],
                            'seen_version' => $row['version'],
                            'old_district' => $row['district'],
                            'new_district' => (string) $expected->district,
                            'source_digest' => $currentDigest,
                        ];
                    } else {
                        $staleNullResets[] = [
                            'id' => $row['id'],
                            'locale' => $row['locale'],
                            'seen_version' => $row['version'],
                            'old_district' => $row['district'],
                            'reason' => $expected->reason ?? $expected->status,
                        ];
                    }
                }
            }

            if ($remediateStale && ($staleUpdates !== [] || $staleNullResets !== [])) {
                $txRes = $this->rows->runScopedWrite($scope, function (Connection $txDb) use ($scope, $staleUpdates, $staleNullResets): array {
                    $appliedUpdates = [];
                    foreach ($staleUpdates as $upd) {
                        $ret = $txDb->selectOne(
                            'UPDATE cst_pickup_points
                                SET district = ?, version = version + 1
                              WHERE installation_id = ? AND site_id = ? AND locale = ?
                                AND id = ? AND version = ? AND district = ?
                             RETURNING id, locale, version',
                            [
                                $upd['new_district'],
                                $scope->installationId,
                                $scope->siteId,
                                $scope->locale,
                                $upd['id'],
                                $upd['seen_version'],
                                $upd['old_district'],
                            ],
                            false,
                        );
                        if ($ret !== null) {
                            $newVer = (int) $ret->version;
                            $this->rows->upsertDistrictStateInTx(
                                db: $txDb,
                                scope: $scope,
                                pointId: $upd['id'],
                                origin: 'backfill',
                                sourceDigest: $upd['source_digest'],
                                recordedVersion: $newVer,
                            );
                            $appliedUpdates[$upd['id'].'|'.$upd['locale']] = [
                                'version' => $newVer,
                                'district' => $upd['new_district'],
                                'sourceDigest' => $upd['source_digest'],
                                'id' => $upd['id'],
                                'locale' => $upd['locale'],
                            ];
                        }
                    }

                    $appliedNulls = [];
                    foreach ($staleNullResets as $rst) {
                        $ret = $txDb->selectOne(
                            'UPDATE cst_pickup_points
                                SET district = NULL, version = version + 1
                              WHERE installation_id = ? AND site_id = ? AND locale = ?
                                AND id = ? AND version = ? AND district = ?
                             RETURNING id, locale, version',
                            [
                                $scope->installationId,
                                $scope->siteId,
                                $scope->locale,
                                $rst['id'],
                                $rst['seen_version'],
                                $rst['old_district'],
                            ],
                            false,
                        );
                        if ($ret !== null) {
                            $this->rows->deleteDistrictStateInTx($txDb, $scope, $rst['id']);
                            $appliedNulls[] = [
                                'id' => $rst['id'],
                                'locale' => $rst['locale'],
                                'version' => (int) $ret->version,
                                'reason' => $rst['reason'],
                            ];
                        }
                    }

                    return ['updates' => $appliedUpdates, 'nulls' => $appliedNulls];
                });

                $remediated += count($txRes['updates']);
                foreach ($txRes['nulls'] as $info) {
                    ++$remediatedToNull;
                    ++$nullRemaining;
                    $disputed[] = $info;
                }
            }
        }

        return new ReconcileResult(
            totalScanned: $totalScanned,
            unchangedVerified: $unchangedVerified,
            preservedManual: $preservedManual,
            remediated: $remediated,
            remediatedToNull: $remediatedToNull,
            nullRemaining: $nullRemaining,
            staleDetected: $staleDetected,
            manualReviewRequired: $manualReviewRequired,
            disputed: $disputed,
        );
    }

    /**
     * Gate before any future `ALTER COLUMN district SET NOT NULL` release.
     * Refuses tightening while any NULL/blank row, disputed/stale item, or active N-1 writer remains.
     *
     * @return array{ready: bool, totalRows: int, nullCount: int, blankCount: int, valuesDigest: string}
     */
    public function assertReadyForTightening(
        SiteScope $scope,
        Viewer $viewer,
        bool $oldWritersStopped,
        ?ReconcileResult $reconcile = null,
    ): array {
        $this->assertAuthorized($scope, $viewer);
        $stats = $this->computeScopeDigest($scope);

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
        if ($reconcile !== null && ! $reconcile->isClean()) {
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
     * across all rows in SiteScope (for comparing clean v2 vs upgraded v1->v2 and before/after repeat).
     *
     * @return array{totalRows: int, nullCount: int, blankCount: int, valuesDigest: string}
     */
    public function computeScopeDigest(SiteScope $scope): array
    {
        $db = $this->db->connection($this->rows->connectionName());
        $counts = $db->selectOne(
            "SELECT count(*) AS total_rows,
                    count(*) FILTER (WHERE district IS NULL) AS null_count,
                    count(*) FILTER (WHERE district IS NOT NULL AND btrim(district) = '') AS blank_count
               FROM cst_pickup_points
              WHERE installation_id = ? AND site_id = ? AND locale = ?",
            [$scope->installationId, $scope->siteId, $scope->locale],
            false,
        );

        // Stream ordered deterministic digest in compact chunks (order-sensitive by id, locale)
        $ctx = hash_init('sha256');
        $cursorId = null;
        $cursorLocale = null;
        while (true) {
            $params = [$scope->installationId, $scope->siteId, $scope->locale];
            $cursorSql = '';
            if ($cursorId !== null && $cursorLocale !== null) {
                $cursorSql = ' AND (id, locale) > (?, ?)';
                $params[] = $cursorId;
                $params[] = $cursorLocale;
            }
            $params[] = 2000;

            $batch = $db->select(
                "SELECT id, locale, city_id, title, address, provider, point_code, district
                   FROM cst_pickup_points
                  WHERE installation_id = ? AND site_id = ? AND locale = ?{$cursorSql}
                  ORDER BY id, locale
                  LIMIT ?",
                $params,
                false,
            );
            if ($batch === []) {
                break;
            }
            foreach ($batch as $row) {
                $cursorId = (string) $row->id;
                $cursorLocale = (string) $row->locale;
                hash_update($ctx, json_encode([
                    $cursorId,
                    $cursorLocale,
                    (string) $row->city_id,
                    (string) $row->title,
                    $row->address !== null ? (string) $row->address : null,
                    $row->provider !== null ? (string) $row->provider : null,
                    $row->point_code !== null ? (string) $row->point_code : null,
                    $row->district !== null ? (string) $row->district : null,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            }
            unset($batch);
        }

        return [
            'totalRows' => (int) ($counts->total_rows ?? 0),
            'nullCount' => (int) ($counts->null_count ?? 0),
            'blankCount' => (int) ($counts->blank_count ?? 0),
            'valuesDigest' => hash_final($ctx),
        ];
    }

    public function countNullDistricts(SiteScope $scope): int
    {
        $db = $this->db->connection($this->rows->connectionName());
        $row = $db->selectOne(
            'SELECT count(*) AS cnt FROM cst_pickup_points WHERE installation_id = ? AND site_id = ? AND locale = ? AND district IS NULL',
            [$scope->installationId, $scope->siteId, $scope->locale],
            false,
        );

        return (int) ($row->cnt ?? 0);
    }

    private function assertAuthorized(SiteScope $scope, Viewer $viewer): void
    {
        if (! app()->bound(SiteScope::class) || app(SiteScope::class) != $scope) {
            throw new Denied('hidden', 404);
        }
        if ($viewer->kind() === ViewerKind::Guest || ! app(\FlexCMS\Sites\Context\SiteDataContext::class)->has()) {
            throw new Denied('forbidden', 403);
        }
        if ($viewer != Viewer::authenticated($scope)) {
            throw new Denied('principal', 403);
        }
    }

    /**
     * @return list<array{id: string, locale: string, version: int, city_id: string, address: ?string, provider: ?string, point_code: ?string}>
     */
    private function fetchNullBatch(SiteScope $scope, ?string $afterId, ?string $afterLocale, int $limit): array
    {
        $db = $this->db->connection($this->rows->connectionName());
        $params = [$scope->installationId, $scope->siteId, $scope->locale];
        $cursorSql = '';
        if ($afterId !== null && $afterLocale !== null) {
            $cursorSql = ' AND (id, locale) > (?, ?)';
            $params[] = $afterId;
            $params[] = $afterLocale;
        }
        $params[] = $limit;

        $rows = $db->select(
            "SELECT id, locale, version, city_id, address, provider, point_code
               FROM cst_pickup_points
              WHERE installation_id = ? AND site_id = ? AND locale = ?
                AND district IS NULL{$cursorSql}
              ORDER BY id, locale
              LIMIT ?",
            $params,
            false,
        );

        return array_map(static fn (object $r): array => [
            'id' => (string) $r->id,
            'locale' => (string) $r->locale,
            'version' => (int) $r->version,
            'city_id' => (string) $r->city_id,
            'address' => $r->address !== null ? (string) $r->address : null,
            'provider' => $r->provider !== null ? (string) $r->provider : null,
            'point_code' => $r->point_code !== null ? (string) $r->point_code : null,
        ], $rows);
    }

    /**
     * @return list<array{id: string, locale: string, version: int, city_id: string, title: string, address: ?string, provider: ?string, point_code: ?string, district: ?string, state_origin: ?string, state_source_digest: ?string, state_recorded_version: ?int}>
     */
    private function fetchAllBatchWithState(Connection $db, SiteScope $scope, ?string $afterId, ?string $afterLocale, int $limit): array
    {
        $params = [$scope->installationId, $scope->siteId, $scope->locale];
        $cursorSql = '';
        if ($afterId !== null && $afterLocale !== null) {
            $cursorSql = ' AND (p.id, p.locale) > (?, ?)';
            $params[] = $afterId;
            $params[] = $afterLocale;
        }
        $params[] = $limit;

        $rows = $db->select(
            "SELECT p.id, p.locale, p.version, p.city_id, p.title, p.address, p.provider, p.point_code, p.district,
                    s.origin AS state_origin, s.source_digest AS state_source_digest, s.recorded_version AS state_recorded_version
               FROM cst_pickup_points p
               LEFT JOIN cst_pickup_district_state s
                 ON (s.installation_id, s.site_id, s.point_id, s.locale) =
                    (p.installation_id, p.site_id, p.id, p.locale)
              WHERE p.installation_id = ? AND p.site_id = ? AND p.locale = ?{$cursorSql}
              ORDER BY p.id, p.locale
              LIMIT ?",
            $params,
            false,
        );

        return array_map(static fn (object $r): array => [
            'id' => (string) $r->id,
            'locale' => (string) $r->locale,
            'version' => (int) $r->version,
            'city_id' => (string) $r->city_id,
            'title' => (string) $r->title,
            'address' => $r->address !== null ? (string) $r->address : null,
            'provider' => $r->provider !== null ? (string) $r->provider : null,
            'point_code' => $r->point_code !== null ? (string) $r->point_code : null,
            'district' => $r->district !== null ? (string) $r->district : null,
            'state_origin' => $r->state_origin !== null ? (string) $r->state_origin : null,
            'state_source_digest' => $r->state_source_digest !== null ? (string) $r->state_source_digest : null,
            'state_recorded_version' => $r->state_recorded_version !== null ? (int) $r->state_recorded_version : null,
        ], $rows);
    }

    /**
     * Atomically upserts district provenance rows into `cst_pickup_district_state` inside the same transaction.
     *
     * @param  list<array{id: string, locale: string, origin: string, source_digest: string, recorded_version: int}>  $rows
     */
    private function executeBulkUpsertDistrictState(Connection $db, SiteScope $scope, array $rows): void
    {
        $ids = [];
        $locales = [];
        $origins = [];
        $digests = [];
        $versions = [];

        foreach ($rows as $row) {
            $ids[] = $row['id'];
            $locales[] = $row['locale'];
            $origins[] = $row['origin'];
            $digests[] = $row['source_digest'];
            $versions[] = (string) $row['recorded_version'];
        }

        $db->statement(
            'INSERT INTO cst_pickup_district_state
                (installation_id, site_id, point_id, locale, origin, source_digest, recorded_version)
             SELECT ?, ?, v.point_id, v.locale, v.origin, v.source_digest, v.recorded_version
               FROM (
                   SELECT unnest(CAST(? AS varchar[])) AS point_id,
                          unnest(CAST(? AS varchar[])) AS locale,
                          unnest(CAST(? AS varchar[])) AS origin,
                          unnest(CAST(? AS varchar[])) AS source_digest,
                          unnest(CAST(? AS bigint[])) AS recorded_version
               ) AS v
             ON CONFLICT (installation_id, site_id, point_id, locale)
             DO UPDATE SET
                origin = EXCLUDED.origin,
                source_digest = EXCLUDED.source_digest,
                recorded_version = EXCLUDED.recorded_version',
            [
                $scope->installationId,
                $scope->siteId,
                self::pgTextArray($ids),
                self::pgTextArray($locales),
                self::pgTextArray($origins),
                self::pgTextArray($digests),
                '{'.implode(',', $versions).'}',
            ],
        );
    }

    /**
     * Executes conditional CAS update (`version = seen AND district IS NULL`) for a whole batch
     * via PostgreSQL typed array unnest + RETURNING.
     *
     * @param  list<array{id: string, locale: string, seen_version: int, district: string, source_digest: string}>  $items
     * @return array<string, array{id: string, locale: string, version: int}>
     */
    private function executeBulkCasUpdate(Connection $db, SiteScope $scope, array $items): array
    {
        $ids = [];
        $locales = [];
        $versions = [];
        $districts = [];

        foreach ($items as $item) {
            $ids[] = $item['id'];
            $locales[] = $item['locale'];
            $versions[] = (string) $item['seen_version'];
            $districts[] = $item['district'];
        }

        $returned = $db->select(
            'UPDATE cst_pickup_points AS p
                SET district = v.district, version = p.version + 1
               FROM (
                   SELECT unnest(CAST(? AS varchar[])) AS id,
                          unnest(CAST(? AS varchar[])) AS locale,
                          unnest(CAST(? AS bigint[])) AS seen_version,
                          unnest(CAST(? AS varchar[])) AS district
               ) AS v
              WHERE p.installation_id = ?
                AND p.site_id = ?
                AND p.locale = ?
                AND p.id = v.id
                AND p.locale = v.locale
                AND p.version = v.seen_version
                AND p.district IS NULL
             RETURNING p.id, p.locale, p.version',
            [
                self::pgTextArray($ids),
                self::pgTextArray($locales),
                '{'.implode(',', $versions).'}',
                self::pgTextArray($districts),
                $scope->installationId,
                $scope->siteId,
                $scope->locale,
            ],
            false,
        );

        $applied = [];
        foreach ($returned as $row) {
            $key = ((string) $row->id).'|'.((string) $row->locale);
            $applied[$key] = [
                'id' => (string) $row->id,
                'locale' => (string) $row->locale,
                'version' => (int) $row->version,
            ];
        }

        return $applied;
    }

    /**
     * Re-reads every row where CAS updated 0 rows to classify manual correction vs concurrent update.
     *
     * @param  list<array{id: string, locale: string, seen_version: int, district: string, source_digest: string}>  $missed
     * @return list<array{id: string, locale: string, seenVersion: int, currentVersion: ?int, outcome: string, district: ?string, sourceDigest: string}>
     */
    private function diagnoseConflicts(Connection $db, SiteScope $scope, array $missed): array
    {
        $details = [];
        foreach ($missed as $item) {
            $current = $db->selectOne(
                'SELECT version, city_id, address, provider, point_code, district
                   FROM cst_pickup_points
                  WHERE installation_id = ? AND site_id = ? AND locale = ? AND id = ?',
                [$scope->installationId, $scope->siteId, $item['locale'], $item['id']],
                false,
            );
            if ($current === null) {
                $details[] = [
                    'id' => $item['id'],
                    'locale' => $item['locale'],
                    'seenVersion' => $item['seen_version'],
                    'currentVersion' => null,
                    'outcome' => 'row_deleted',
                    'district' => null,
                    'sourceDigest' => $item['source_digest'],
                ];
                continue;
            }

            $curDistrict = $current->district !== null ? (string) $current->district : null;
            $curDigest = PointRows::sourceDigest(
                (string) $current->city_id,
                $current->address !== null ? (string) $current->address : null,
                $current->provider !== null ? (string) $current->provider : null,
                $current->point_code !== null ? (string) $current->point_code : null,
            );

            $outcome = $curDistrict !== null
                ? 'manual_correction_preserved'
                : 'concurrent_version_conflict';

            $details[] = [
                'id' => $item['id'],
                'locale' => $item['locale'],
                'seenVersion' => $item['seen_version'],
                'currentVersion' => (int) $current->version,
                'outcome' => $outcome,
                'district' => $curDistrict,
                'sourceDigest' => $curDigest,
            ];
        }

        return $details;
    }

    /**
     * @return array{lastId: ?string, lastLocale: ?string}
     */
    private function readCursorFile(string $path, SiteScope $scope, string $expectedDirDigest, int $expectedRulesVersion): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new PickupDomainException('unreadable_cursor', "Unable to read cursor file: {$path}", 500);
        }
        try {
            /** @var mixed $data */
            $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new PickupDomainException('corrupt_cursor', "Malformed cursor JSON in {$path}", 409, previous: $e);
        }
        if (! is_array($data)) {
            throw new PickupDomainException('corrupt_cursor', "Cursor file must contain a JSON object: {$path}", 409);
        }

        if (($data['setId'] ?? null) !== PickupModule::SET_ID
            || ($data['installationId'] ?? null) !== $scope->installationId
            || ($data['siteId'] ?? null) !== $scope->siteId
            || ($data['locale'] ?? null) !== $scope->locale
            || ! is_int($data['rulesVersion'] ?? null)
            || $data['rulesVersion'] !== $expectedRulesVersion
            || ! is_string($data['directoryDigest'] ?? null)
            || ! hash_equals($expectedDirDigest, $data['directoryDigest'])) {
            throw new PickupDomainException(
                'stale_cursor',
                'Cursor file does not match active setId, SiteScope, locale, rulesVersion, or directory digest.',
                409,
                [
                    'expectedSetId' => PickupModule::SET_ID,
                    'actualSetId' => $data['setId'] ?? null,
                    'expectedSiteId' => $scope->siteId,
                    'actualSiteId' => $data['siteId'] ?? null,
                    'expectedLocale' => $scope->locale,
                    'actualLocale' => $data['locale'] ?? null,
                    'expectedRulesVersion' => $expectedRulesVersion,
                    'actualRulesVersion' => $data['rulesVersion'] ?? null,
                    'expectedDigest' => $expectedDirDigest,
                    'actualDigest' => $data['directoryDigest'] ?? null,
                ],
            );
        }

        return [
            'lastId' => isset($data['lastId']) && is_string($data['lastId']) ? $data['lastId'] : null,
            'lastLocale' => isset($data['lastLocale']) && is_string($data['lastLocale']) ? $data['lastLocale'] : null,
        ];
    }

    private function writeCursorAtomic(
        string $path,
        SiteScope $scope,
        string $dirDigest,
        int $rulesVersion,
        ?string $lastId,
        ?string $lastLocale,
        int $processed,
    ): void {
        $this->writeJsonAtomic($path, [
            'setId' => PickupModule::SET_ID,
            'installationId' => $scope->installationId,
            'siteId' => $scope->siteId,
            'locale' => $scope->locale,
            'directoryDigest' => $dirDigest,
            'rulesVersion' => $rulesVersion,
            'lastId' => $lastId,
            'lastLocale' => $lastLocale,
            'processed' => $processed,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function writeJsonAtomic(string $path, array $data): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(6));
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", LOCK_EX);
        rename($tmp, $path);
    }

    /** @param list<string> $values */
    private static function pgTextArray(array $values): string
    {
        $escaped = array_map(
            static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"',
            $values,
        );

        return '{'.implode(',', $escaped).'}';
    }
}
