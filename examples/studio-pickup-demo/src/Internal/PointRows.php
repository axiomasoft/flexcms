<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Internal;

use Closure;
use Examples\PickupDemo\Contracts\LinkedPointAdapter;
use Examples\PickupDemo\Contracts\PhotoUsageVerifier;
use Examples\PickupDemo\Exceptions\PickupDomainException;
use Examples\PickupDemo\Generated\PickupPointFields;
use Examples\PickupDemo\Models\PickupPointRow;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\DataScopeFactory;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Contracts\WorkScopeRunner;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Single scoped repository for Studio Pickup tables (`cst_cities`, `cst_pickup_points`, `cst_pickup_photos`).
 * Every method takes ExecutionContext explicitly. All writes wrap CoreX WorkScopeRunner::run inside DB::transaction()
 * with zero SQL queries before the transaction; reads never open LocalWrite tickets.
 */
final readonly class PointRows
{
    public const string PROVIDER_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,63}$/';

    public const string POINT_CODE_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,190}$/';

    public function __construct(
        private DatabaseManager $db,
        private ?LinkedPointAdapter $linkedAdapter = null,
        private string $connectionName = 'pgsql',
        private ?PhotoUsageVerifier $photoVerifier = null,
    ) {}

    public function connectionName(): string
    {
        return $this->connectionName;
    }

    public static function sourceDigest(string $cityId, ?string $address, ?string $provider, ?string $pointCode): string
    {
        $payload = [
            'address' => $address !== null ? trim($address) : null,
            'city_id' => $cityId,
            'point_code' => $pointCode,
            'provider' => $provider,
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Save or update a city strictly inside ExecutionContext (installation_id, site_id, locale).
     */
    public function saveCity(ExecutionContext $scope, string $cityId, string $title, ?int $expectedVersion = null): int
    {
        $this->assertActiveScope($scope);
        if (trim($cityId) === '' || strlen($cityId) > 96) {
            throw new PickupDomainException('invalid_city_id', 'City ID must be 1..96 characters.', 422);
        }
        if (trim($title) === '' || mb_strlen($title) > 120) {
            throw new PickupDomainException('invalid_city_title', 'City title must be non-blank and <= 120 chars.', 422);
        }

        return $this->runScopedWrite($scope, function (Connection $db) use ($scope, $cityId, $title, $expectedVersion): int {
            $base = $db->table('cst_cities')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->scope->scopeId)
                ->where('id', $cityId)
                ->where('locale', $scope->locale);

            if ($expectedVersion === null) {
                $db->table('cst_cities')->insert([
                    'installation_id' => $scope->installationId,
                    'site_id' => $scope->scope->scopeId,
                    'id' => $cityId,
                    'locale' => $scope->locale,
                    'title' => $title,
                    'version' => 1,
                ]);

                return 1;
            }

            $current = (clone $base)->lockForUpdate()->value('version');
            if ($current === null || (int) $current !== $expectedVersion) {
                throw new PickupDomainException('stale_city', "Stale city version for '{$cityId}'.", 409, [
                    'cityId' => $cityId,
                    'expected' => $expectedVersion,
                    'actual' => $current !== null ? (int) $current : null,
                ]);
            }
            $updated = (clone $base)->where('version', $expectedVersion)->update([
                'title' => $title,
                'version' => $expectedVersion + 1,
            ]);
            if ($updated !== 1) {
                throw new PickupDomainException('stale_city', "Concurrent modification on city '{$cityId}'.", 409);
            }

            return $expectedVersion + 1;
        });
    }

    /**
     * N-1 (v1) creator: inserts ONLY v1 columns without referencing or requiring `district`.
     */
    public function createPointV1(ExecutionContext $scope, PointChange $change): int
    {
        $this->assertActiveScope($scope);
        $this->validateChange($scope, $change, requireDistrict: false, allowDistrict: false);

        return $this->runScopedWrite($scope, function (Connection $db) use ($scope, $change): int {
            $this->assertCityExistsInScope($db, $scope, $change->cityId);

            $db->table('cst_pickup_points')->insert([
                'installation_id' => $scope->installationId,
                'site_id' => $scope->scope->scopeId,
                'id' => $change->id,
                'locale' => $scope->locale,
                'version' => 1,
                'title' => $change->title,
                'address' => $change->address,
                'city_id' => $change->cityId,
                'hours_text' => $change->hoursText,
                'provider' => $change->provider,
                'point_code' => $change->pointCode,
            ]);

            if ($change->photos !== null) {
                $this->replacePhotosInTx($db, $scope, $change->id, $change->photos);
            }

            return 1;
        });
    }

    /**
     * N (v2) creator: enforces v2 form validation (`district` required on create, <= 120 chars).
     */
    public function createPointV2(ExecutionContext $scope, PointChange $change): int
    {
        $this->assertActiveScope($scope);
        $this->validateChange($scope, $change, requireDistrict: true, allowDistrict: true);

        return $this->runScopedWrite($scope, function (Connection $db) use ($scope, $change): int {
            $this->assertCityExistsInScope($db, $scope, $change->cityId);

            $db->table('cst_pickup_points')->insert([
                'installation_id' => $scope->installationId,
                'site_id' => $scope->scope->scopeId,
                'id' => $change->id,
                'locale' => $scope->locale,
                'version' => 1,
                'title' => $change->title,
                'address' => $change->address,
                'city_id' => $change->cityId,
                'hours_text' => $change->hoursText,
                'provider' => $change->provider,
                'point_code' => $change->pointCode,
                'district' => $change->district,
            ]);

            $this->upsertDistrictStateInTx(
                db: $db,
                scope: $scope,
                pointId: $change->id,
                origin: 'manual',
                sourceDigest: self::sourceDigest($change->cityId, $change->address, $change->provider, $change->pointCode),
                recordedVersion: 1,
            );

            if ($change->photos !== null) {
                $this->replacePhotosInTx($db, $scope, $change->id, $change->photos);
            }

            return 1;
        });
    }

    /**
     * N-1 (v1) updater: updates ONLY explicit v1 columns (never overwrites or clears `district`) under CAS version check.
     */
    public function updatePointV1(ExecutionContext $scope, PointChange $change, int $expectedVersion): int
    {
        $this->assertActiveScope($scope);
        $this->validateChange($scope, $change, requireDistrict: false, allowDistrict: false);

        return $this->runScopedWrite($scope, function (Connection $db) use ($scope, $change, $expectedVersion): int {
            $this->assertCityExistsInScope($db, $scope, $change->cityId);

            $query = PickupPointRow::on($this->connectionName)
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->scope->scopeId)
                ->where('locale', $scope->locale)
                ->where('id', $change->id);

            $before = (clone $query)->getQuery()->lockForUpdate()->first();
            if ($before === null) {
                throw new PickupDomainException('point_not_found', "Pickup point '{$change->id}' not found in scope.", 404);
            }
            $beforeVersion = self::int($before->version);
            if ($beforeVersion !== $expectedVersion) {
                throw new PickupDomainException('stale_point', "Stale version on '{$change->id}'.", 409, [
                    'id' => $change->id,
                    'expected' => $expectedVersion,
                    'actual' => $beforeVersion,
                ]);
            }

            $rows = (clone $query)->where('version', $expectedVersion)->update([
                'title' => $change->title,
                'address' => $change->address,
                'city_id' => $change->cityId,
                'hours_text' => $change->hoursText,
                'provider' => $change->provider,
                'point_code' => $change->pointCode,
                'version' => $expectedVersion + 1,
            ]);
            if ($rows !== 1) {
                throw new PickupDomainException('stale_point', "CAS conflict updating '{$change->id}'.", 409);
            }

            if ($change->photos !== null) {
                $this->replacePhotosInTx($db, $scope, $change->id, $change->photos);
            }

            return $expectedVersion + 1;
        });
    }

    /**
     * Editor contract matching plan/specs/editor/classes.md (`PointRows::writeIfCurrent`).
     * Returns true when CAS succeeds, false on stale version conflict (rolling back its LocalWrite ticket cleanly).
     */
    public function writeIfCurrent(ExecutionContext $scope, PointChange $change, int $seen): bool
    {
        $this->assertActiveScope($scope);
        $this->validateChange($scope, $change, requireDistrict: false, allowDistrict: $change->hasDistrict);

        try {
            $this->runScopedWrite($scope, function (Connection $db) use ($scope, $change, $seen): void {
                $this->assertCityExistsInScope($db, $scope, $change->cityId);

                $query = PickupPointRow::on($this->connectionName)
                    ->where('installation_id', $scope->installationId)
                    ->where('site_id', $scope->scope->scopeId)
                    ->where('locale', $scope->locale)
                    ->where('id', $change->id);

                $before = (clone $query)->getQuery()->lockForUpdate()->first();
                if ($before === null || self::int($before->version) !== $seen) {
                    throw new PickupDomainException('stale_point', "CAS mismatch on '{$change->id}'.", 409);
                }

                $update = [
                    'title' => $change->title,
                    'address' => $change->address,
                    'city_id' => $change->cityId,
                    'hours_text' => $change->hoursText,
                    'provider' => $change->provider,
                    'point_code' => $change->pointCode,
                    'version' => $seen + 1,
                ];
                if ($change->hasDistrict) {
                    $update['district'] = $change->district;
                }

                $rows = (clone $query)->where('version', $seen)->update($update);
                if ($rows !== 1) {
                    throw new PickupDomainException('stale_point', "CAS conflict on '{$change->id}'.", 409);
                }

                if ($change->hasDistrict) {
                    if ($change->district !== null) {
                        $this->upsertDistrictStateInTx(
                            db: $db,
                            scope: $scope,
                            pointId: $change->id,
                            origin: 'manual',
                            sourceDigest: self::sourceDigest($change->cityId, $change->address, $change->provider, $change->pointCode),
                            recordedVersion: $seen + 1,
                        );
                    } else {
                        $this->deleteDistrictStateInTx($db, $scope, $change->id);
                    }
                }

                if ($change->photos !== null) {
                    $this->replacePhotosInTx($db, $scope, $change->id, $change->photos);
                }
            });

            return true;
        } catch (PickupDomainException $e) {
            if ($e->errorCode === 'stale_point') {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Explicit manual correction of `district` by new v2 code under CAS version check.
     */
    public function manualCorrectDistrict(ExecutionContext $scope, string $pointId, string $district, int $expectedVersion): int
    {
        $this->assertActiveScope($scope);
        $trimmed = trim($district);
        if ($trimmed === '' || mb_strlen($trimmed) > 120) {
            throw new PickupDomainException('invalid_district', 'District must be non-blank and <= 120 characters.', 422);
        }

        return $this->runScopedWrite($scope, function (Connection $db) use ($scope, $pointId, $trimmed, $expectedVersion): int {
            $query = PickupPointRow::on($this->connectionName)
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->scope->scopeId)
                ->where('locale', $scope->locale)
                ->where('id', $pointId);

            $before = (clone $query)->getQuery()->lockForUpdate()->first();
            if ($before === null) {
                throw new PickupDomainException('point_not_found', "Pickup point '{$pointId}' not found in scope.", 404);
            }
            $beforeVersion = self::int($before->version);
            if ($beforeVersion !== $expectedVersion) {
                throw new PickupDomainException('stale_point', "Stale version during manual district correction for '{$pointId}'.", 409, [
                    'id' => $pointId,
                    'expected' => $expectedVersion,
                    'actual' => $beforeVersion,
                ]);
            }

            $rows = (clone $query)->where('version', $expectedVersion)->update([
                'district' => $trimmed,
                'version' => $expectedVersion + 1,
            ]);
            if ($rows !== 1) {
                throw new PickupDomainException('stale_point', "CAS conflict correcting district for '{$pointId}'.", 409);
            }

            $address = $before->address;
            $provider = $before->provider;
            $pointCode = $before->point_code;
            $this->upsertDistrictStateInTx(
                db: $db,
                scope: $scope,
                pointId: $pointId,
                origin: 'manual',
                sourceDigest: self::sourceDigest(
                    self::str($before->city_id),
                    $address !== null ? self::str($address) : null,
                    $provider !== null ? self::str($provider) : null,
                    $pointCode !== null ? self::str($pointCode) : null,
                ),
                recordedVersion: $expectedVersion + 1,
            );

            return $expectedVersion + 1;
        });
    }

    /**
     * Selects a page of pickup points with city join and one batched photo query (02-pickup.md).
     * Never builds string IN (...) lists; uses PostgreSQL typed array parameter ANY(CAST(:ids AS varchar[])).
     *
     * @return list<array<string, mixed>>
     */
    public function selectByCity(
        ExecutionContext $scope,
        string $cityId,
        int $limit = 12,
        ?string $afterId = null,
        int $schemaVersion = 2,
        bool $lockForConfirm = false,
    ): array {
        $this->assertActiveScope($scope);
        $limit = max(1, min(100, $limit));
        $db = $this->db->connection($this->connectionName);

        $includeDistrict = $schemaVersion >= 2 && in_array('district', PickupPointFields::columns($schemaVersion), true);
        $selectCols = 'p.id, p.version, p.title, p.address, p.hours_text, p.provider, p.point_code'
            .($includeDistrict ? ', p.district' : '')
            .', c.id AS city_id, c.title AS city_title, c.version AS city_version';

        $params = [
            $scope->installationId,
            $scope->scope->scopeId,
            $scope->locale,
            $cityId,
        ];
        $cursorClause = '';
        if ($afterId !== null && $afterId !== '') {
            $cursorClause = ' AND p.id > ?';
            $params[] = $afterId;
        }
        $params[] = $limit;

        $lockSql = $lockForConfirm ? ' FOR SHARE OF p, c' : '';

        $rows = $db->select(
            "SELECT {$selectCols}
               FROM cst_pickup_points p
               JOIN cst_cities c
                 ON (c.installation_id, c.site_id, c.id, c.locale) =
                    (p.installation_id, p.site_id, p.city_id, p.locale)
              WHERE p.installation_id = ? AND p.site_id = ? AND p.locale = ?
                AND p.city_id = ?{$cursorClause}
              ORDER BY p.id
              LIMIT ?{$lockSql}",
            $params,
            false,
        );

        if ($rows === []) {
            return [];
        }

        $ids = array_values(array_map(static function (mixed $r): string {
            assert(is_object($r) && property_exists($r, 'id'));

            return self::str($r->id);
        }, $rows));
        $photosByPoint = $this->fetchPhotosBatch($db, $scope, $ids, $lockForConfirm);

        $result = [];
        foreach ($rows as $row) {
            assert(is_object($row) && property_exists($row, 'id') && property_exists($row, 'version')
                && property_exists($row, 'title') && property_exists($row, 'address')
                && property_exists($row, 'city_id') && property_exists($row, 'city_title')
                && property_exists($row, 'city_version') && property_exists($row, 'hours_text')
                && property_exists($row, 'provider') && property_exists($row, 'point_code'));
            $id = self::str($row->id);
            $item = [
                'id' => $id,
                'version' => self::int($row->version),
                'title' => self::str($row->title),
                'address' => $row->address !== null ? self::str($row->address) : null,
                'cityId' => self::str($row->city_id),
                'cityTitle' => self::str($row->city_title),
                'cityVersion' => self::int($row->city_version),
                'hoursText' => $row->hours_text !== null ? self::str($row->hours_text) : null,
                'pickupRef' => ($row->provider !== null && $row->point_code !== null)
                    ? ['provider' => self::str($row->provider), 'code' => self::str($row->point_code)]
                    : null,
                'photos' => $photosByPoint[$id] ?? [],
            ];
            if ($includeDistrict) {
                assert(property_exists($row, 'district'));
                $item['district'] = $row->district !== null ? self::str($row->district) : null;
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Reads one point strictly inside ExecutionContext. Never creates a LocalWrite ticket.
     *
     * @return ?array<string, mixed>
     */
    public function readPoint(ExecutionContext $scope, string $pointId, int $schemaVersion = 2): ?array
    {
        $this->assertActiveScope($scope);
        $db = $this->db->connection($this->connectionName);

        $cols = ['id', 'locale', 'version', 'title', 'address', 'city_id', 'hours_text', 'provider', 'point_code'];
        if ($schemaVersion >= 2) {
            $cols[] = 'district';
        }
        $row = $db->table('cst_pickup_points')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('locale', $scope->locale)
            ->where('id', $pointId)
            ->first($cols);

        if ($row === null) {
            return null;
        }

        $photos = $this->fetchPhotosBatch($db, $scope, [$pointId], false)[$pointId] ?? [];
        $data = [
            'id' => self::str($row->id),
            'locale' => self::str($row->locale),
            'version' => self::int($row->version),
            'title' => self::str($row->title),
            'address' => $row->address !== null ? self::str($row->address) : null,
            'cityId' => self::str($row->city_id),
            'hoursText' => $row->hours_text !== null ? self::str($row->hours_text) : null,
            'provider' => $row->provider !== null ? self::str($row->provider) : null,
            'pointCode' => $row->point_code !== null ? self::str($row->point_code) : null,
            'photos' => $photos,
        ];
        if ($schemaVersion >= 2) {
            $data['district'] = $row->district !== null ? self::str($row->district) : null;
        }

        return $data;
    }

    /**
     * Wraps a write closure in DB::transaction() + CoreX WorkScopeRunner::run() (T03 contract).
     * Zero SQL queries run before DB::transaction().
     *
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    public function runScopedWrite(ExecutionContext $scope, Closure $work): mixed
    {
        $this->assertActiveScope($scope);
        if (! app()->bound(ExecutionContext::class)) {
            throw new \RuntimeException('principal', 403);
        }

        $db = $this->db->connection($this->connectionName);

        return $db->transaction(function () use ($db, $work): mixed {
            $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());

            return app(WorkScopeRunner::class)->run($data, function () use ($db, $data, $work): mixed {
                app(CurrentWorkScope::class)->assert($data, $db);

                return $work($db);
            });
        });
    }

    /**
     * @param  list<string>  $pointIds
     * @return array<string, list<array{position: int, fileRef: string, alt: string, decorative: bool}>>
     */
    private function fetchPhotosBatch(Connection $db, ExecutionContext $scope, array $pointIds, bool $lockForShare): array
    {
        if ($pointIds === []) {
            return [];
        }
        $pgArray = self::encodePgVarcharArray($pointIds);
        $lockSql = $lockForShare ? ' FOR SHARE' : '';

        $rows = $db->select(
            "SELECT point_id, position, file_ref, alt, decorative
               FROM cst_pickup_photos
              WHERE installation_id = ? AND site_id = ? AND locale = ?
                AND point_id = ANY(CAST(? AS varchar[]))
              ORDER BY point_id, position{$lockSql}",
            [$scope->installationId, $scope->scope->scopeId, $scope->locale, $pgArray],
            false,
        );

        $grouped = [];
        foreach ($rows as $row) {
            assert(is_object($row) && property_exists($row, 'point_id') && property_exists($row, 'position')
                && property_exists($row, 'file_ref') && property_exists($row, 'alt')
                && property_exists($row, 'decorative'));
            $grouped[self::str($row->point_id)][] = [
                'position' => self::int($row->position),
                'fileRef' => self::str($row->file_ref),
                'alt' => self::str($row->alt),
                'decorative' => (bool) $row->decorative,
            ];
        }

        return $grouped;
    }

    /** @param list<string> $values */
    private static function encodePgVarcharArray(array $values): string
    {
        $escaped = array_map(
            static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"',
            $values,
        );

        return '{'.implode(',', $escaped).'}';
    }

    /**
     * Atomically records district provenance inside the active scoped write transaction.
     */
    public function upsertDistrictStateInTx(
        Connection $db,
        ExecutionContext $scope,
        string $pointId,
        string $origin,
        string $sourceDigest,
        int $recordedVersion,
    ): void {
        $db->statement(
            'INSERT INTO cst_pickup_district_state
                (installation_id, site_id, point_id, locale, origin, source_digest, recorded_version)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (installation_id, site_id, point_id, locale)
             DO UPDATE SET
                origin = EXCLUDED.origin,
                source_digest = EXCLUDED.source_digest,
                recorded_version = EXCLUDED.recorded_version',
            [
                $scope->installationId,
                $scope->scope->scopeId,
                $pointId,
                $scope->locale,
                $origin,
                $sourceDigest,
                $recordedVersion,
            ],
        );
    }

    public function deleteDistrictStateInTx(Connection $db, ExecutionContext $scope, string $pointId): void
    {
        $db->table('cst_pickup_district_state')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('point_id', $pointId)
            ->where('locale', $scope->locale)
            ->delete();
    }

    /** @param list<PointPhotoInput> $photos */
    private function replacePhotosInTx(Connection $db, ExecutionContext $scope, string $pointId, array $photos): void
    {
        $db->table('cst_pickup_photos')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('point_id', $pointId)
            ->where('locale', $scope->locale)
            ->delete();

        $rows = [];
        foreach ($photos as $idx => $photo) {
            $rows[] = [
                'installation_id' => $scope->installationId,
                'site_id' => $scope->scope->scopeId,
                'point_id' => $pointId,
                'locale' => $scope->locale,
                'position' => $idx + 1,
                'file_ref' => $photo->fileRef,
                'alt' => $photo->decorative ? '' : $photo->alt,
                'decorative' => $photo->decorative,
            ];
        }

        if ($rows !== []) {
            $db->table('cst_pickup_photos')->insert($rows);
        }
    }

    private function assertCityExistsInScope(Connection $db, ExecutionContext $scope, string $cityId): void
    {
        $exists = $db->table('cst_cities')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('id', $cityId)
            ->where('locale', $scope->locale)
            ->exists();

        if (! $exists) {
            throw new PickupDomainException(
                'invalid_city_scope',
                "City '{$cityId}' does not exist in site '{$scope->scope->scopeId}' and locale '{$scope->locale}'.",
                422,
                ['cityId' => $cityId, 'siteId' => $scope->scope->scopeId, 'locale' => $scope->locale],
            );
        }
    }

    private function assertActiveScope(ExecutionContext $scope): void
    {
        if (! app()->bound(ExecutionContext::class) || ! app(ExecutionContext::class)->equals($scope)) {
            throw new \RuntimeException('hidden', 404);
        }
    }

    private function validateChange(ExecutionContext $scope, PointChange $change, bool $requireDistrict, bool $allowDistrict): void
    {
        // Reject forbidden Shipping / Commerce fields before opening any transaction
        foreach (array_keys($change->extraFields) as $extraKey) {
            $lower = strtolower($extraKey);
            if (in_array($lower, Field::FORBIDDEN_SHIPPING_NAMES, true)
                || str_starts_with($lower, 'shipping_')
                || str_starts_with($lower, 'commerz_')
                || str_starts_with($lower, 'checkout_')) {
                throw new PickupDomainException(
                    'shipping_coupling_forbidden',
                    "Editorial pickup point cannot import Shipping/Commerce field '{$extraKey}'.",
                    422,
                    ['field' => $extraKey],
                );
            }
            throw new PickupDomainException(
                'unknown_field',
                "Unknown field '{$extraKey}' on studio.pickup-point.",
                422,
                ['field' => $extraKey],
            );
        }

        if (trim($change->id) === '' || strlen($change->id) > 96) {
            throw new PickupDomainException('invalid_point_id', 'Point ID must be 1..96 characters.', 422);
        }
        if (trim($change->title) === '' || mb_strlen($change->title) > 120) {
            throw new PickupDomainException('invalid_title', 'Point title must be non-blank and <= 120 characters.', 422);
        }
        if ($change->hoursText !== null && (trim($change->hoursText) === '' || mb_strlen($change->hoursText) > 512)) {
            throw new PickupDomainException('invalid_hours_text', 'Hours text must be null or non-blank <= 512 characters.', 422);
        }

        $hasProvider = $change->provider !== null;
        $hasCode = $change->pointCode !== null;
        $hasAddress = $change->address !== null;

        if ($hasProvider !== $hasCode) {
            throw new PickupDomainException(
                'partial_pickup_ref',
                'External pickupRef {provider, code} must either provide both parts or omit both.',
                422,
            );
        }

        if ($hasProvider && $hasAddress) {
            throw new PickupDomainException(
                'conflicting_destination',
                'Linked pickup card cannot store an editorial execution address.',
                422,
            );
        }

        if (! $hasProvider && ! $hasAddress) {
            throw new PickupDomainException(
                'missing_destination',
                'Standalone pickup point requires a non-blank editorial address.',
                422,
            );
        }

        if ($hasAddress && (trim($change->address) === '' || mb_strlen($change->address) > 512)) {
            throw new PickupDomainException('invalid_address', 'Editorial address must be non-blank and <= 512 characters.', 422);
        }

        if ($hasProvider) {
            if (preg_match(self::PROVIDER_PATTERN, $change->provider) !== 1
                || preg_match(self::POINT_CODE_PATTERN, $change->pointCode) !== 1) {
                throw new PickupDomainException('invalid_pickup_ref', 'Invalid provider or point_code syntax.', 422);
            }
            if (! $this->linkedAdapter instanceof LinkedPointAdapter) {
                throw new PickupDomainException(
                    'shipping_adapter_unavailable',
                    'Linked pickup point requires a registered Shipping/Store adapter; rejected in pure CMS.',
                    422,
                    ['provider' => $change->provider, 'code' => $change->pointCode],
                );
            }
            $check = $this->linkedAdapter->check($scope, $change->provider, $change->pointCode);
            if (! $check->exists) {
                throw new PickupDomainException(
                    'unknown_linked_point',
                    "Linked pickup point '{$change->provider}:{$change->pointCode}' was not approved by adapter.",
                    422,
                    ['provider' => $change->provider, 'code' => $change->pointCode],
                );
            }
        }

        if ($requireDistrict) {
            if ($change->district === null || trim($change->district) === '' || mb_strlen($change->district) > 120) {
                throw new PickupDomainException(
                    'invalid_district',
                    'District is required on v2 creation and must be non-blank <= 120 characters.',
                    422,
                );
            }
        } elseif ($allowDistrict && $change->hasDistrict && $change->district !== null) {
            if (trim($change->district) === '' || mb_strlen($change->district) > 120) {
                throw new PickupDomainException(
                    'invalid_district',
                    'District must be null or non-blank <= 120 characters.',
                    422,
                );
            }
        }

        if ($change->photos !== null) {
            foreach ($change->photos as $idx => $photo) {
                if (! Str::isUuid($photo->fileRef)) {
                    throw new PickupDomainException('invalid_photo_ref', 'Photo at position '.($idx + 1).' must reference a valid UUID.', 422);
                }
                if ($photo->decorative && $photo->alt !== '') {
                    throw new PickupDomainException('invalid_photo_alt', 'Decorative photo must have an empty alt text.', 422);
                }
                if (! $photo->decorative && (trim($photo->alt) === '' || mb_strlen($photo->alt) > 512)) {
                    throw new PickupDomainException('invalid_photo_alt', 'Non-decorative photo requires non-blank alt text <= 512 chars.', 422);
                }
                if (! $this->photoVerifier instanceof PhotoUsageVerifier) {
                    throw new PickupDomainException(
                        'photo_usage_verifier_unavailable',
                        'Photo attachment requires a registered PhotoUsageVerifier to confirm approved usage in scope.',
                        422,
                        [
                            'fileRef' => $photo->fileRef,
                            'siteId' => $scope->scope->scopeId,
                            'locale' => $scope->locale,
                        ],
                    );
                }
                if (! $this->photoVerifier->isApproved($scope, $photo->fileRef)) {
                    throw new PickupDomainException(
                        'unapproved_photo_usage',
                        "Photo '{$photo->fileRef}' is not approved for use in site '{$scope->scope->scopeId}' and locale '{$scope->locale}'.",
                        422,
                        [
                            'fileRef' => $photo->fileRef,
                            'siteId' => $scope->scope->scopeId,
                            'locale' => $scope->locale,
                        ],
                    );
                }
            }
        }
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
