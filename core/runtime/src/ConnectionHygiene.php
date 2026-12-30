<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use Illuminate\Database\DatabaseManager;
use PDO;
use Throwable;

final readonly class ConnectionHygiene
{
    public const int POISON_EXIT = 75;

    public function __construct(private DatabaseManager $database) {}

    /** @return array<int, array{PDO, string, mixed}> */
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
                    $handles[spl_object_id($pdo)] = [$pdo, $connection->getDriverName(), $connection->getConfig('search_path')];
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
            foreach ($this->idleHandles() as [$pdo, $driver, $searchPath]) {
                if ($driver !== 'pgsql') {
                    continue;
                }
                if ($pdo->exec('DISCARD ALL') === false) {
                    throw new RuntimePoisonedException('PostgreSQL session reset failed.', self::POISON_EXIT);
                }
                TenantSqlTransaction::clearPoison($pdo);
                $normalizedPath = self::normalizeSearchPath($searchPath);
                if ($normalizedPath !== null) {
                    $setting = $pdo->prepare("SELECT pg_catalog.set_config('search_path', ?, false)");
                    if ($setting === false || ! $setting->execute([$normalizedPath->toSetConfigValue()])) {
                        throw new RuntimePoisonedException('PostgreSQL search_path restore failed.', self::POISON_EXIT);
                    }
                }
            }
        } catch (Throwable $failure) {
            throw $failure instanceof RuntimePoisonedException ? $failure
                : new RuntimePoisonedException('Could not reset database connections.', self::POISON_EXIT, $failure);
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
