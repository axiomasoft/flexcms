<?php

declare(strict_types=1);

namespace Studio\Pickup\Commands;

use FlexCMS\Sites\SiteScope;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Studio\Pickup\Exceptions\PickupDomainException;
use Studio\Pickup\Internal\PointRows;
use Studio\Pickup\PickupModule;

/**
 * Performs batched PostgreSQL reads, conditional CAS updates, provenance upserts,
 * conflict diagnostics, scope digests, and atomic cursor persistence for district backfill.
 */
final readonly class DistrictBatchUpdater
{
    public function __construct(
        private DatabaseManager $db,
        private PointRows $rows,
    ) {}

    /**
     * @return list<array{id: string, locale: string, version: int, city_id: string, address: ?string, provider: ?string, point_code: ?string}>
     */
    public function fetchNullBatch(SiteScope $scope, ?string $afterId, ?string $afterLocale, int $limit): array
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
     * Executes conditional CAS update (`version = seen AND district IS NULL`) for a whole batch
     * via PostgreSQL typed array unnest + RETURNING.
     *
     * @param  list<array{id: string, locale: string, seen_version: int, district: string, source_digest: string}>  $items
     * @return array<string, array{id: string, locale: string, version: int}>
     */
    public function executeBulkCasUpdate(Connection $db, SiteScope $scope, array $items): array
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
     * Atomically upserts district provenance rows into `cst_pickup_district_state` inside the same transaction.
     *
     * @param  list<array{id: string, locale: string, origin: string, source_digest: string, recorded_version: int}>  $rows
     */
    public function executeBulkUpsertDistrictState(Connection $db, SiteScope $scope, array $rows): void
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
     * Re-reads every row where CAS updated 0 rows to classify manual correction vs concurrent update.
     *
     * @param  list<array{id: string, locale: string, seen_version: int, district: string, source_digest: string}>  $missed
     * @return list<array{id: string, locale: string, seenVersion: int, currentVersion: ?int, outcome: string, district: ?string, sourceDigest: string}>
     */
    public function diagnoseConflicts(Connection $db, SiteScope $scope, array $missed): array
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

            $details[] = [
                'id' => $item['id'],
                'locale' => $item['locale'],
                'seenVersion' => $item['seen_version'],
                'currentVersion' => (int) $current->version,
                'outcome' => $curDistrict !== null ? 'manual_correction_preserved' : 'concurrent_version_conflict',
                'district' => $curDistrict,
                'sourceDigest' => $curDigest,
            ];
        }

        return $details;
    }

    /**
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

    /**
     * @return array{lastId: ?string, lastLocale: ?string}
     */
    public function readCursorFile(string $path, SiteScope $scope, string $expectedDirDigest, int $expectedRulesVersion): array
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

    public function writeCursorAtomic(
        string $path,
        SiteScope $scope,
        string $dirDigest,
        int $rulesVersion,
        ?string $lastId,
        ?string $lastLocale,
        int $processed,
    ): void {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $data = [
            'setId' => PickupModule::SET_ID,
            'installationId' => $scope->installationId,
            'siteId' => $scope->siteId,
            'locale' => $scope->locale,
            'directoryDigest' => $dirDigest,
            'rulesVersion' => $rulesVersion,
            'lastId' => $lastId,
            'lastLocale' => $lastLocale,
            'processed' => $processed,
        ];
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
