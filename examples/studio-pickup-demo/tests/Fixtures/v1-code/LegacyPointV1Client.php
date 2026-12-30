<?php

declare(strict_types=1);

namespace Examples\PickupDemo\LegacyV1;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\DataScopeFactory;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Contracts\WorkScopeRunner;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Examples\PickupDemo\Exceptions\PickupDomainException;

/**
 * Standalone, isolated v1 (N-1) application client.
 * Completely unaware of v2 `district` column or `cst_pickup_district_state` table.
 * Exercises explicit v1 column lists for INSERT, UPDATE (CAS), and SELECT during the rollback window and N06 tests.
 */
final readonly class LegacyPointV1Client
{
    public function __construct(
        private DatabaseManager $db,
        private string $connectionName = 'pgsql',
    ) {}

    public function createPoint(
        ExecutionContext $scope,
        string $id,
        string $cityId,
        string $title,
        string $address,
        ?string $hoursText = null,
    ): int {
        return $this->runScopedWrite($scope, static function (Connection $db) use ($scope, $id, $cityId, $title, $address, $hoursText): int {
            $db->table('cst_pickup_points')->insert([
                'installation_id' => $scope->installationId,
                'site_id' => $scope->scope->scopeId,
                'id' => $id,
                'locale' => $scope->locale,
                'version' => 1,
                'title' => $title,
                'address' => $address,
                'city_id' => $cityId,
                'hours_text' => $hoursText,
                'provider' => null,
                'point_code' => null,
            ]);

            return 1;
        });
    }

    public function updatePoint(
        ExecutionContext $scope,
        string $id,
        string $cityId,
        string $title,
        string $address,
        int $expectedVersion,
        ?string $hoursText = null,
    ): int {
        return $this->runScopedWrite($scope, static function (Connection $db) use ($scope, $id, $cityId, $title, $address, $expectedVersion, $hoursText): int {
            $updated = $db->table('cst_pickup_points')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->scope->scopeId)
                ->where('locale', $scope->locale)
                ->where('id', $id)
                ->where('version', $expectedVersion)
                ->update([
                    'title' => $title,
                    'address' => $address,
                    'city_id' => $cityId,
                    'hours_text' => $hoursText,
                    'provider' => null,
                    'point_code' => null,
                    'version' => $expectedVersion + 1,
                ]);
            if ($updated !== 1) {
                throw new PickupDomainException('stale_point', "Legacy v1 CAS conflict updating '{$id}'.", 409);
            }

            return $expectedVersion + 1;
        });
    }

    /**
     * Reads v1 columns only without referencing `district`.
     *
     * @return list<array{id: string, version: int, title: string, address: ?string, cityId: string, hoursText: ?string}>
     */
    public function readByCity(ExecutionContext $scope, string $cityId, int $limit = 12): array
    {
        if (! app()->bound(ExecutionContext::class) || app(ExecutionContext::class) != $scope) {
            throw new \RuntimeException('hidden', 404);
        }

        $rows = $this->db->connection($this->connectionName)->select(
            'SELECT p.id, p.version, p.title, p.address, p.city_id, p.hours_text
               FROM cst_pickup_points p
              WHERE p.installation_id = ? AND p.site_id = ? AND p.locale = ?
                AND p.city_id = ?
              ORDER BY p.id
              LIMIT ?',
            [$scope->installationId, $scope->scope->scopeId, $scope->locale, $cityId, $limit],
            false,
        );

        return array_map(static fn (object $r): array => [
            'id' => (string) $r->id,
            'version' => (int) $r->version,
            'title' => (string) $r->title,
            'address' => $r->address !== null ? (string) $r->address : null,
            'cityId' => (string) $r->city_id,
            'hoursText' => $r->hours_text !== null ? (string) $r->hours_text : null,
        ], $rows);
    }

    /**
     * @template T
     * @param  \Closure(Connection): T  $work
     * @return T
     */
    private function runScopedWrite(ExecutionContext $scope, \Closure $work): mixed
    {
        if (! app()->bound(ExecutionContext::class) || app(ExecutionContext::class) != $scope) {
            throw new \RuntimeException('hidden', 404);
        }
        if (! app()->bound('sites.data')) {
            throw new \RuntimeException('principal', 403);
        }
        $db = $this->db->connection($this->connectionName);

        return $db->transaction(static function () use ($db, $work): mixed {
            $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());

            return app(WorkScopeRunner::class)->run($data, static function () use ($db, $data, $work): mixed {
                app(CurrentWorkScope::class)->assert($data, $db);

                return $work($db);
            });
        });
    }
}
