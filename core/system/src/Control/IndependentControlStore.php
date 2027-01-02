<?php

declare(strict_types=1);

namespace Flex\System\Control;

use Flex\Foundation\Context\Contracts\ControlStoreIsolation;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use PDO;
use RuntimeException;
use WeakMap;

/**
 * Verifies that the `control` database lives on a physically independent PostgreSQL cluster
 * and recovery group from `app`, using live `pg_control_system()` against `shared/proofs/topology.json`.
 */
final class IndependentControlStore implements ControlStoreIsolation
{
    /** @var WeakMap<PDO, array{db: string, cluster: string}>|null */
    private static ?WeakMap $clusterIdentities = null;

    public function __construct(
        private readonly ?string $topologyPath = null,
    ) {}

    /**
     * @return array{
     *   deploymentId: string,
     *   app: array{systemIdentifier: string, database: string, recoveryGroup: string},
     *   control: array{systemIdentifier: string, database: string, recoveryGroup: string}
     * }
     */
    public function topology(): array
    {
        $path = $this->topologyPath ?? base_path('shared/proofs/topology.json');
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('system.topology_missing');
        }
        $raw = file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            throw new RuntimeException('system.topology_invalid');
        }

        // Normalize golden-vector topology format
        $deploymentId = $data['deploymentId'] ?? ($data['deployment'] ?? null);
        $app = $data['app'] ?? (isset($data['appCluster']) ? [
            'systemIdentifier' => $data['appCluster'],
            'database' => $data['appDatabase'] ?? '',
            'recoveryGroup' => $data['appRecovery'] ?? '',
        ] : null);
        $control = $data['control'] ?? (isset($data['controlCluster']) ? [
            'systemIdentifier' => $data['controlCluster'],
            'database' => $data['controlDatabase'] ?? '',
            'recoveryGroup' => $data['controlRecovery'] ?? '',
        ] : null);

        if (! is_string($deploymentId) || trim($deploymentId) === ''
            || ! is_array($app) || ! is_array($control)
            || ! is_string($app['systemIdentifier'] ?? null) || trim($app['systemIdentifier']) === ''
            || ! is_string($app['database'] ?? null) || trim($app['database']) === ''
            || ! is_string($app['recoveryGroup'] ?? null) || trim($app['recoveryGroup']) === ''
            || ! is_string($control['systemIdentifier'] ?? null) || trim($control['systemIdentifier']) === ''
            || ! is_string($control['database'] ?? null) || trim($control['database']) === ''
            || ! is_string($control['recoveryGroup'] ?? null) || trim($control['recoveryGroup']) === '') {
            throw new RuntimeException('system.topology_incomplete');
        }

        if ($app['systemIdentifier'] === $control['systemIdentifier']) {
            throw new RuntimeException('system.control_cluster_not_independent');
        }

        if ($app['recoveryGroup'] === $control['recoveryGroup']) {
            throw new RuntimeException('system.control_recovery_group_not_independent');
        }

        return [
            'deploymentId' => $deploymentId,
            'app' => [
                'systemIdentifier' => $app['systemIdentifier'],
                'database' => $app['database'],
                'recoveryGroup' => $app['recoveryGroup'],
            ],
            'control' => [
                'systemIdentifier' => $control['systemIdentifier'],
                'database' => $control['database'],
                'recoveryGroup' => $control['recoveryGroup'],
            ],
        ];
    }

    public function verify(ConnectionInterface $control, string $deploymentId): void
    {
        $topology = $this->topology();
        if ($topology['deploymentId'] !== $deploymentId) {
            throw new RuntimeException('system.deployment_mismatch');
        }

        $row = $this->readClusterIdentity($control);
        if ($row['cluster'] === $topology['app']['systemIdentifier']) {
            throw new RuntimeException('system.control_aliases_app_cluster');
        }
        if ($row['cluster'] !== $topology['control']['systemIdentifier']
            || $row['db'] !== $topology['control']['database']) {
            throw new RuntimeException('system.control_cluster_mismatch');
        }
    }

    /**
     * @return array{
     *   deploymentId: string,
     *   app: array{systemIdentifier: string, database: string, recoveryGroup: string},
     *   control: array{systemIdentifier: string, database: string, recoveryGroup: string}
     * }
     */
    public function application(ConnectionInterface $app): array
    {
        $topology = $this->topology();
        $row = $this->readClusterIdentity($app);
        if ($row['cluster'] !== $topology['app']['systemIdentifier']
            || $row['db'] !== $topology['app']['database']) {
            throw new RuntimeException('system.app_cluster_mismatch');
        }

        return $topology;
    }

    /** @return array{db: string, cluster: string} */
    private function readClusterIdentity(ConnectionInterface $connection): array
    {
        $pdo = $connection instanceof Connection ? $connection->getPdo() : null;
        if ($pdo instanceof PDO) {
            self::$clusterIdentities ??= new WeakMap;
            $cached = self::$clusterIdentities[$pdo] ?? null;
            if ($cached !== null) {
                return $cached;
            }
        }

        $row = $connection->selectOne(
            'SELECT current_database() AS db, system_identifier::text AS cluster FROM pg_control_system()',
            [],
            false,
        );
        if (! is_object($row) || ! is_string($row->db ?? null) || ! is_string($row->cluster ?? null)) {
            throw new RuntimeException('system.pg_control_system_unavailable');
        }

        $identity = ['db' => $row->db, 'cluster' => $row->cluster];
        if ($pdo instanceof PDO) {
            self::$clusterIdentities ??= new WeakMap;
            self::$clusterIdentities[$pdo] = $identity;
        }

        return $identity;
    }
}
