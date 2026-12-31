<?php

declare(strict_types=1);

namespace Flex\Search\Internal\Index;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Foundation\Laravel\ReferenceWrites;
use Flex\Kernel\Support\TypedValue;
use Flex\Search\Index\Contracts\ActiveGenerations;
use Flex\Search\Index\Data\IndexTarget;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use LogicException;
use Packman\Attributes\Internal;
use stdClass;

#[Internal]
final readonly class LaneStore implements ActiveGenerations
{
    public const string LANES = 'srch_lanes';

    public const string GENERATIONS = 'srch_generations';

    public const string DIRTY = 'srch_dirty';

    public const string RUNS = 'srch_rebuilds';

    public const string SUBMISSIONS = 'srch_submissions';

    public function __construct(private DatabaseManager $database, private CurrentWorkScope $current, public string $backend, public string $cluster) {}

    public function db(DataScope $scope, bool $worker = false): ConnectionInterface
    {
        if ($worker && $scope->principalKind !== 'service') {
            throw new LogicException('Search maintenance requires a service principal.');
        }
        $db = $this->database->connection();
        $this->current->assert(scope: $scope, connection: $db);

        return $db;
    }

    /** @return array<string,string|int> */
    public function identity(DataScope $scope): array
    {
        return [
            'deployment_id' => $scope->deploymentId, 'binding_id' => $scope->bindingId,
            'binding_generation' => $scope->bindingGeneration, 'restore_epoch' => $scope->restoreEpoch,
            'account_id' => $scope->accountId, 'account_incarnation' => $scope->accountIncarnation,
            'workspace_scope' => $scope->workspaceId === null ? 'account' : 'workspace:'.$scope->workspaceId,
            'backend' => $this->backend, 'cluster' => $this->cluster,
        ];
    }

    /** @return array<string,string|int> */
    public function laneIdentity(DataScope $scope, EntityHandle $entity): array
    {
        $identity = [...$this->identity($scope), 'entity' => $entity->value];

        return ['lane_key' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), ...$identity];
    }

    public function lane(ConnectionInterface $db, DataScope $scope, EntityHandle $entity, bool $create = false): stdClass
    {
        $this->current->assert(scope: $scope, connection: $db);
        $identity = $this->laneIdentity(scope: $scope, entity: $entity);

        if ($create) {
            ReferenceWrites::enlist(connection: $db, scope: $scope, producer: 'flexcms/search', kind: 'search-lane', witness: ['entity' => $entity->value, 'backend' => $this->backend]);
            $db->table(self::LANES)->insertOrIgnore($identity);
        }

        return $db->table(self::LANES)->where($identity)->lockForUpdate()->firstOrFail();
    }

    public function refLane(ConnectionInterface $db, DataScope $scope, string $ref): stdClass
    {
        $this->current->assert(scope: $scope, connection: $db);

        return $db->table(self::LANES)->where($this->identity($scope))->whereIn('lane_key',
            $db->table(self::RUNS)->select('lane_key')->where('rebuild_id', $ref))->lockForUpdate()->firstOrFail();
    }

    public static function generation(ConnectionInterface $db, stdClass $lane, int $number): Builder
    {
        return $db->table(self::GENERATIONS)->where('lane_key', TypedValue::text($lane->lane_key))->where('generation', $number);
    }

    public function target(DataScope $scope, EntityHandle $entity, stdClass $generation): IndexTarget
    {
        return new IndexTarget(scope: $scope, entity: $entity, backend: $this->backend, cluster: $this->cluster, generation: TypedValue::integer($generation->generation),
            uid: TypedValue::text($generation->uid), mappingDigest: TypedValue::text($generation->mapping_digest), allocationId: TypedValue::text($generation->allocation_id));
    }

    public function active(DataScope $scope, EntityHandle $entity): ?IndexTarget
    {
        $db = $this->db($scope);
        $identity = $this->laneIdentity(scope: $scope, entity: $entity);
        $active = $db->table(self::LANES)->select('active_generation')->where($identity);
        $gen = $db->table(self::GENERATIONS)->useWritePdo()->where('lane_key', $identity['lane_key'])->where('cluster', $this->cluster)
            ->where('state', 'active')->whereIn('generation', $active)->first();

        return $gen === null ? null : $this->target(scope: $scope, entity: $entity, generation: $gen);
    }

    public static function one(int $count): void
    {
        if ($count !== 1) {
            throw new LogicException('Search generation claim lost.');
        }
    }
}
