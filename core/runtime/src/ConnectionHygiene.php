<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Kernel\Database\TenantSqlTransaction;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Outbox\DirtySet\RuntimePoisonedException;
use Illuminate\Database\DatabaseManager;
use PDO;
use Throwable;

final readonly class ConnectionHygiene
{
    public const int POISON_EXIT = 75;

    public function __construct(private DatabaseManager $database) {}

    /** @return array<int, array{PDO, string, mixed, mixed, mixed, mixed}> */
    private function idleHandles(): array
    {
        $connections = $this->database->getConnections();
        $handles = [];
        foreach ($connections as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw new RuntimePoisonedException('Open transaction at runtime boundary.', self::POISON_EXIT);
            }

            // Raw handles avoid opening previously unused connections during cleanup.
            foreach ([$connection->getRawPdo(), $connection->getRawReadPdo()] as $pdo) {
                if ($pdo instanceof PDO) {
                    $handles[spl_object_id($pdo)] = [
                        $pdo,
                        $connection->getDriverName(),
                        $connection->getConfig('search_path'),
                        $connection->getConfig('timezone'),
                        $connection->getConfig('isolation_level'),
                        $connection->getConfig('synchronous_commit'),
                    ];
                }
            }
        }
        foreach ($handles as [$pdo]) {
            if ($pdo->inTransaction()) {
                throw new RuntimePoisonedException('Untracked PDO transaction at runtime boundary.', self::POISON_EXIT);
            }
        }

        return $handles;
    }

    public function assertIdle(): void
    {
        $this->idleHandles();
    }

    public function resetAll(): void
    {
        try {
            foreach ($this->idleHandles() as [$pdo, $driver, $searchPath, $timezone, $isolationLevel, $syncCommit]) {
                if ($driver !== 'pgsql') {
                    continue;
                }
                if ($pdo->exec('DISCARD ALL') === false) {
                    throw new RuntimePoisonedException('PostgreSQL session reset failed.', self::POISON_EXIT);
                }
                TenantSqlTransaction::clearPoison($pdo);
                $normalizedPath = self::normalizeSearchPath($searchPath);
                if ($normalizedPath !== null) {
                    self::restoreSetting($pdo, 'search_path', $normalizedPath->toSetConfigValue(), 'PostgreSQL search_path restore failed.');
                }
                if (is_string($timezone) && $timezone !== '') {
                    self::restoreSetting($pdo, 'TimeZone', $timezone, 'PostgreSQL TimeZone restore failed.');
                }
                if (is_string($isolationLevel)) {
                    $normalizedIsolation = strtolower(trim($isolationLevel));
                    if (in_array($normalizedIsolation, ['read uncommitted', 'read committed', 'repeatable read', 'serializable'], true)) {
                        self::restoreSetting($pdo, 'default_transaction_isolation', $normalizedIsolation, 'PostgreSQL default_transaction_isolation restore failed.');
                    }
                }
                if (is_string($syncCommit)) {
                    $normalizedSync = strtolower(trim($syncCommit));
                    if (in_array($normalizedSync, ['on', 'off', 'local', 'remote_write', 'remote_apply'], true)) {
                        self::restoreSetting($pdo, 'synchronous_commit', $normalizedSync, 'PostgreSQL synchronous_commit restore failed.');
                    }
                }
            }
        } catch (Throwable $failure) {
            throw $failure instanceof RuntimePoisonedException ? $failure
                : new RuntimePoisonedException('Could not reset database connections.', self::POISON_EXIT, $failure);
        }
    }

    private static function restoreSetting(PDO $pdo, string $name, string $value, string $errorMessage): void
    {
        $setting = $pdo->prepare('SELECT pg_catalog.set_config(?, ?, false)');
        if ($setting === false || ! $setting->execute([$name, $value])) {
            throw new RuntimePoisonedException($errorMessage, self::POISON_EXIT);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function around(callable $work): mixed
    {
        $this->resetAll();
        try {
            return $work();
        } finally {
            $this->resetAll();
        }
    }

    private static function normalizeSearchPath(mixed $searchPath): ?SchemaSearchPath
    {
        if (is_string($searchPath)) {
            return SchemaSearchPath::from($searchPath);
        }
        if (! is_array($searchPath) || ! array_is_list($searchPath)) {
            return null;
        }
        $schemas = [];
        foreach ($searchPath as $schema) {
            if (! is_string($schema)) {
                throw new RuntimePoisonedException('Invalid PostgreSQL search_path configuration.', self::POISON_EXIT);
            }
            $schemas[] = $schema;
        }

        return SchemaSearchPath::from($schemas);
    }
}
