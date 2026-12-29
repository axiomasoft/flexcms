<?php

declare(strict_types=1);

namespace Tenant\Postgres\Data\Binding;

use InvalidArgumentException;
use Packman\Attributes\Api;
use SensitiveParameter;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\PostgresRoute;

/**
 * Per-cluster PostgreSQL endpoints decoupling direct management (:5432) from pooled runtime (:6432).
 */
#[Api(since: '1.0')]
final readonly class ClusterRoute
{
    /** @var array<string, mixed> */
    public array $managementRoute;

    /** @var array<string, mixed> */
    public array $runtimeRoute;

    /**
     * @param  array<string, mixed>  $managementRoute
     * @param  array<string, mixed>  $runtimeRoute
     */
    public function __construct(
        public string $clusterId,
        #[SensitiveParameter]
        array $managementRoute,
        #[SensitiveParameter]
        array $runtimeRoute,
    ) {
        if ($clusterId === '') {
            throw new InvalidArgumentException('Cluster identifier must be non-empty.');
        }

        $this->managementRoute = self::validateEndpoint($managementRoute, 'management');
        $this->runtimeRoute = self::validateEndpoint($runtimeRoute, 'runtime');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'clusterId' => $this->clusterId,
            'managementRoute' => PostgresRoute::redact($this->managementRoute),
            'runtimeRoute' => PostgresRoute::redact($this->runtimeRoute),
        ];
    }

    /** @return array<string, mixed> */
    public function managementRouteFor(?string $database = null): array
    {
        $route = $this->managementRoute;
        if ($database !== null) {
            PostgresIdentifier::assert($database);
            $route['database'] = $database;
        }

        return $route;
    }

    /** @return array<string, mixed> */
    public function runtimeRouteFor(string $database): array
    {
        PostgresIdentifier::assert($database);

        return [...$this->runtimeRoute, 'database' => $database];
    }

    /**
     * @param  array<string, mixed>  $route
     * @return array<string, mixed>
     */
    private static function validateEndpoint(array $route, string $kind): array
    {
        if (! PostgresRoute::isDirect($route)) {
            throw new InvalidArgumentException(sprintf('Cluster %s route must be a direct non-persistent pgsql endpoint.', $kind));
        }

        $host = $route['host'] ?? null;
        $port = $route['port'] ?? 5432;
        if (! is_string($host) || $host === '' || (! is_int($port) && ! is_string($port)) || (int) $port < 1 || (int) $port > 65535) {
            throw new InvalidArgumentException(sprintf('Cluster %s route requires a valid host and port.', $kind));
        }

        return PostgresRoute::enforceNonPersistent($route);
    }
}
