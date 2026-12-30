<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Commands;

use Examples\PickupDemo\Contracts\DistrictDirectory;
use Examples\PickupDemo\Internal\PointRows;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Fail-closed N06 reconciliation pass comparing derived district values against atomic provenance
 * in `cst_pickup_district_state` without losing backfill progress on unchanged rows.
 */
final readonly class DistrictReconciler
{
    public function __construct(
        private DatabaseManager $db,
        private PointRows $rows,
        private DistrictDirectory $directory,
    ) {}

    public function reconcile(
        ExecutionContext $scope,
        bool $remediateStale = false,
        int $batchSize = 5000,
    ): ReconcileResult {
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
                $totalScanned++;
                $cursorId = $row['id'];
                $cursorLocale = $row['locale'];
                $currentDigest = PointRows::sourceDigest($row['city_id'], $row['address'], $row['provider'], $row['point_code']);
                $entryOrigin = $row['state_origin'];
                $entryDigest = $row['state_source_digest'];
                $entryRecordedVersion = $row['state_recorded_version'];

                if ($row['district'] === null) {
                    $nullRemaining++;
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
                        $preservedManual++;
                    } else {
                        $manualReviewRequired[] = [
                            'id' => $row['id'],
                            'locale' => $row['locale'],
                            'version' => $row['version'],
                            'manualDistrict' => $row['district'],
                            'oldSourceDigest' => $entryDigest ?? '',
                            'newSourceDigest' => $currentDigest,
                            'reason' => 'manual_district_source_changed',
                        ];
                    }

                    continue;
                }

                if ($entryOrigin !== 'backfill' || $entryDigest === null) {
                    $manualReviewRequired[] = [
                        'id' => $row['id'],
                        'locale' => $row['locale'],
                        'version' => $row['version'],
                        'manualDistrict' => $row['district'],
                        'oldSourceDigest' => $entryDigest ?? '',
                        'newSourceDigest' => $currentDigest,
                        'reason' => 'unverified_district_origin',
                    ];

                    continue;
                }

                $expected = $this->directory->resolve($row['city_id'], $row['address'], $row['provider'], $row['point_code']);
                $sourceChanged = ! hash_equals($entryDigest, $currentDigest);
                $districtMismatch = $expected->isResolved() && $row['district'] !== $expected->district;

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
                    $unchangedVerified++;

                    continue;
                }

                $staleDetected[] = [
                    'id' => $row['id'],
                    'locale' => $row['locale'],
                    'version' => $row['version'],
                    'oldDistrict' => $row['district'],
                    'expectedDistrict' => $expected->isResolved() ? $expected->district : null,
                    'oldSourceDigest' => $entryDigest,
                    'newSourceDigest' => $currentDigest,
                    'reason' => $expected->isResolved() ? 'stale_district_after_source_change' : ($expected->reason ?? 'stale_district_now_unresolved'),
                ];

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
                $txRes = $this->applyRemediations($scope, $staleUpdates, $staleNullResets);
                $remediated += count($txRes['updates']);
                foreach ($txRes['nulls'] as $info) {
                    $remediatedToNull++;
                    $nullRemaining++;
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
     * @param  list<array{id: string, locale: string, seen_version: int, old_district: string, new_district: string, source_digest: string}>  $staleUpdates
     * @param  list<array{id: string, locale: string, seen_version: int, old_district: string, reason: string}>  $staleNullResets
     * @return array{updates: array<string, array<string, mixed>>, nulls: list<array{id: string, locale: string, version: int, reason: string}>}
     */
    private function applyRemediations(ExecutionContext $scope, array $staleUpdates, array $staleNullResets): array
    {
        return $this->rows->runScopedWrite($scope, function (Connection $txDb) use ($scope, $staleUpdates, $staleNullResets): array {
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
                        $scope->scope->scopeId,
                        $scope->locale,
                        $upd['id'],
                        $upd['seen_version'],
                        $upd['old_district'],
                    ],
                    false,
                );
                if ($ret !== null) {
                    $newVer = self::int($ret->version);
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
                        $scope->scope->scopeId,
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
                        'version' => self::int($ret->version),
                        'reason' => $rst['reason'],
                    ];
                }
            }

            return ['updates' => $appliedUpdates, 'nulls' => $appliedNulls];
        });
    }

    /**
     * @return list<array{id: string, locale: string, version: int, city_id: string, title: string, address: ?string, provider: ?string, point_code: ?string, district: ?string, state_origin: ?string, state_source_digest: ?string, state_recorded_version: ?int}>
     */
    private function fetchAllBatchWithState(Connection $db, ExecutionContext $scope, ?string $afterId, ?string $afterLocale, int $limit): array
    {
        $params = [$scope->installationId, $scope->scope->scopeId, $scope->locale];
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

        return array_values(array_map(static function (mixed $r): array {
            assert(is_object($r) && property_exists($r, 'id') && property_exists($r, 'locale')
                && property_exists($r, 'version') && property_exists($r, 'city_id')
                && property_exists($r, 'title') && property_exists($r, 'address')
                && property_exists($r, 'provider') && property_exists($r, 'point_code')
                && property_exists($r, 'district') && property_exists($r, 'state_origin')
                && property_exists($r, 'state_source_digest') && property_exists($r, 'state_recorded_version'));

            return [
                'id' => self::str($r->id),
                'locale' => self::str($r->locale),
                'version' => self::int($r->version),
                'city_id' => self::str($r->city_id),
                'title' => self::str($r->title),
                'address' => $r->address !== null ? self::str($r->address) : null,
                'provider' => $r->provider !== null ? self::str($r->provider) : null,
                'point_code' => $r->point_code !== null ? self::str($r->point_code) : null,
                'district' => $r->district !== null ? self::str($r->district) : null,
                'state_origin' => $r->state_origin !== null ? self::str($r->state_origin) : null,
                'state_source_digest' => $r->state_source_digest !== null ? self::str($r->state_source_digest) : null,
                'state_recorded_version' => $r->state_recorded_version !== null ? self::int($r->state_recorded_version) : null,
            ];
        }, $rows));
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || is_string($value) || is_float($value) ? (int) $value : 0;
    }
}
