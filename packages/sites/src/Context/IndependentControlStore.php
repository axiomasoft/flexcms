<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use CoreX\Context\Contracts\ControlStoreIsolation;
use CoreX\Context\Exceptions\ScopeAuthorityUnavailable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class IndependentControlStore implements ControlStoreIsolation
{
    /**
     * Operator-owned file outside the application backup. Never infer trust from a DSN.
     *
     * @return array<string, mixed>
     */
    public function topology(): array
    {
        $path = getenv('SITES_TOPOLOGY');
        $raw = $path !== false && $path !== '' && is_readable($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $keys = ['deployment', 'installation', 'appCluster', 'controlCluster', 'appDatabase', 'controlDatabase', 'appRecovery', 'controlRecovery', 'channels'];
        if (! is_array($data) || count($data) !== count($keys) || ! is_array($data['channels'] ?? null)
            || ! array_all(array_slice($keys, 0, -1), static fn (string $k): bool => is_string($data[$k] ?? null) && trim($data[$k]) !== '')
            || ! is_string($data['installation'] ?? null) || ! Str::isUuid($data['installation'])
            || $data['deployment'] !== config('corex.scope.deployment_id')
            || $data['appCluster'] === $data['controlCluster'] || $data['appRecovery'] === $data['controlRecovery']) {
            throw new ScopeAuthorityUnavailable('sites.topology');
        }

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $data[$key];
        }

        return $result;
    }

    public function verify(ConnectionInterface $control, string $deploymentId): void
    {
        $data = $this->topology();
        if ($data['deployment'] !== $deploymentId
            || ! is_string($data['controlCluster'] ?? null)
            || ! is_string($data['controlDatabase'] ?? null)) {
            throw new ScopeAuthorityUnavailable('sites.deployment');
        }
        $this->check($control, $data['controlCluster'], $data['controlDatabase']);
    }

    /** @return array<string, mixed> */
    public function application(ConnectionInterface $connection): array
    {
        $data = $this->topology();
        if (! is_string($data['appCluster'] ?? null) || ! is_string($data['appDatabase'] ?? null)) {
            throw new ScopeAuthorityUnavailable('sites.topology');
        }
        $this->check($connection, $data['appCluster'], $data['appDatabase']);

        return $data;
    }

    private function check(ConnectionInterface $connection, string $cluster, string $database): void
    {
        $row = $connection->selectOne('SELECT current_database() AS db, system_identifier::text AS cluster FROM pg_control_system()', [], false);
        if ($row->cluster !== $cluster || $row->db !== $database) {
            throw new ScopeAuthorityUnavailable('sites.cluster');
        }
    }
}
