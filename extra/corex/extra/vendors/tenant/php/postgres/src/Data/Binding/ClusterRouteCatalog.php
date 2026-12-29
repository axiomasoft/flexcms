<?php

declare(strict_types=1);

namespace Tenant\Postgres\Data\Binding;

use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use SensitiveParameter;
use Tenant\Postgres\Contracts\Binding\ClusterRouteResolver;
use Tenant\Postgres\Internal\Database\DbRow;

/**
 * Immutable per-cluster_id catalog mapping clusters to direct management and pooled runtime routes.
 */
#[Api(since: '1.0')]
final readonly class ClusterRouteCatalog implements ClusterRouteResolver
{
    /** @var array<string, ClusterRoute> */
    private array $clusters;

    /** @param list<ClusterRoute> $clusters */
    public function __construct(#[SensitiveParameter] array $clusters)
    {
        $indexed = [];
        foreach ($clusters as $cluster) {
            if (isset($indexed[$cluster->clusterId])) {
                throw new InvalidArgumentException(sprintf('Duplicate cluster route for "%s".', $cluster->clusterId));
            }
            $indexed[$cluster->clusterId] = $cluster;
        }

        $this->clusters = $indexed;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $redacted = [];
        foreach ($this->clusters as $id => $cluster) {
            $redacted[$id] = $cluster->__debugInfo();
        }

        return ['clusters' => $redacted];
    }

    #[Override]
    public function route(string $clusterId): ClusterRoute
    {
        return $this->forCluster($clusterId);
    }

    #[Override]
    public function has(string $clusterId): bool
    {
        return isset($this->clusters[$clusterId]);
    }

    public function forCluster(string $clusterId): ClusterRoute
    {
        return $this->clusters[$clusterId]
            ?? throw new InvalidArgumentException(sprintf('Unknown cluster route "%s".', $clusterId));
    }

    /** @return array<string, mixed> */
    public function managementRouteFor(string $clusterId, ?string $database = null): array
    {
        return $this->forCluster($clusterId)->managementRouteFor($database);
    }

    /** @return array<string, mixed> */
    public function runtimeRouteFor(object $resource): array
    {
        return $this->forCluster(DbRow::str($resource, 'cluster_id'))
            ->runtimeRouteFor(DbRow::str($resource, 'database_name'));
    }
}
