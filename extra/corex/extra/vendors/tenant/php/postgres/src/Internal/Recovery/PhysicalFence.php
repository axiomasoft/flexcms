<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Recovery;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Exceptions\OperationUnknown;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Throwable;

/** Runs a physical operation under a session advisory lock keyed by the target database; the work can re-check that the same backend still holds it. */
#[Internal]
final readonly class PhysicalFence
{
    public function __construct(private Connection $connection) {}

    /**
     * @template T
     *
     * @param  Closure(Closure(): void): T  $work
     * @return T
     */
    public function run(string $database, Closure $work): mixed
    {
        return $this->runKey('tenant:physical:'.$database, $work);
    }

    /**
     * Fence a secondary target session using the physical lock on distinct servers or a target-session lock on the same server.
     *
     * @template T
     *
     * @param  Closure(Closure(): void): T  $work
     * @return T
     */
    public static function runTarget(Connection $target, Connection $catalog, string $database, Closure $work): mixed
    {
        if ($target === $catalog) {
            return $work(static function (): void {});
        }

        if (self::sameServer($target, $catalog)) {
            return new self($target)->runKey('tenant:physical-target:'.$database, $work);
        }

        return new self($target)->run($database, $work);
    }

    public static function sameServer(Connection $left, Connection $right): bool
    {
        return PostgresRoute::sameEndpoint(DbRow::configMap($left), DbRow::configMap($right));
    }

    /**
     * Verify that the given advisory lock key is currently held by the active backend on the connection.
     */
    public static function isAdvisoryLockHeld(Connection $connection, string $key): bool
    {
        $held = DbRow::raw(DbRow::expect($connection->selectOne("SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype='advisory' AND pid=pg_backend_pid() AND granted AND objsubid=1 AND classid=((hashtextextended(?,0) >> 32) & 4294967295)::oid AND objid=(hashtextextended(?,0) & 4294967295)::oid) AS held", [$key, $key])), 'held');

        return in_array($held, [true, 't', 1], true);
    }

    /**
     * @template T
     *
     * @param  Closure(Closure(): void): T  $work
     * @return T
     */
    public function runKey(string $key, Closure $work): mixed
    {
        if ($this->connection->transactionLevel() !== 0) {
            throw new OperationUnknown('Physical operation requires a nontransactional session.');
        }
        $pdo = $this->connection->getPdo();
        $acquiredRow = DbRow::expect($this->connection->selectOne(
            'SELECT pg_backend_pid() AS pid, pg_try_advisory_lock(hashtextextended(?,0)) AS locked',
            [$key],
        ));
        $pid = DbRow::raw($acquiredRow, 'pid');
        $acquired = DbRow::raw($acquiredRow, 'locked');
        if (! in_array($acquired, [true, 't', 1], true)) {
            throw new ResourceQuarantined('Physical target is fenced by another backend.');
        }
        $fence = function () use ($pdo, $pid, $key): void {
            if ($this->connection->getPdo() !== $pdo) {
                throw new OperationUnknown('Physical session lost; outcome unknown.');
            }
            $check = DbRow::expect($this->connection->selectOne(
                "SELECT pg_backend_pid() AS pid, EXISTS (SELECT 1 FROM pg_locks WHERE locktype='advisory' AND pid=pg_backend_pid() AND granted AND objsubid=1 AND classid=((hashtextextended(?,0) >> 32) & 4294967295)::oid AND objid=(hashtextextended(?,0) & 4294967295)::oid) AS held",
                [$key, $key],
            ));
            if (DbRow::raw($check, 'pid') !== $pid) {
                throw new OperationUnknown('Physical session lost; outcome unknown.');
            }
            if (! in_array(DbRow::raw($check, 'held'), [true, 't', 1], true)) {
                throw new OperationUnknown('Physical fence lost; outcome unknown.');
            }
        };
        try {
            $fence();

            return $work($fence);
        } finally {
            try {
                if ($this->connection->getPdo() === $pdo) {
                    $this->connection->select('SELECT pg_advisory_unlock(hashtextextended(?,0))', [$key]);
                }
            } catch (Throwable) {
            }
        }
    }

    /**
     * Iteratively acquire multiple session advisory locks on one backend without recursion.
     *
     * @template T
     *
     * @param  list<string>  $keys
     * @param  Closure(): T  $work
     * @return T
     */
    public function runKeys(array $keys, Closure $work): mixed
    {
        if ($keys === []) {
            return $work();
        }
        if ($this->connection->transactionLevel() !== 0) {
            throw new OperationUnknown('Physical operation requires a nontransactional session.');
        }

        $pdo = $this->connection->getPdo();
        $pid = null;
        $acquired = [];

        try {
            foreach ($keys as $key) {
                $row = DbRow::expect($this->connection->selectOne(
                    'SELECT pg_backend_pid() AS pid, pg_try_advisory_lock(hashtextextended(?,0)) AS locked',
                    [$key],
                ));
                $currentPid = DbRow::raw($row, 'pid');
                if ($pid === null) {
                    $pid = $currentPid;
                } elseif ($this->connection->getPdo() !== $pdo || $currentPid !== $pid) {
                    throw new OperationUnknown('Physical session lost; outcome unknown.');
                }
                if (! in_array(DbRow::raw($row, 'locked'), [true, 't', 1], true)) {
                    throw new ResourceQuarantined('Physical target is fenced by another backend.');
                }
                $acquired[] = $key;
            }

            foreach ($acquired as $key) {
                if ($this->connection->getPdo() !== $pdo) {
                    throw new OperationUnknown('Physical session lost; outcome unknown.');
                }
                $check = DbRow::expect($this->connection->selectOne(
                    "SELECT pg_backend_pid() AS pid, EXISTS (SELECT 1 FROM pg_locks WHERE locktype='advisory' AND pid=pg_backend_pid() AND granted AND objsubid=1 AND classid=((hashtextextended(?,0) >> 32) & 4294967295)::oid AND objid=(hashtextextended(?,0) & 4294967295)::oid) AS held",
                    [$key, $key],
                ));
                if (DbRow::raw($check, 'pid') !== $pid) {
                    throw new OperationUnknown('Physical session lost; outcome unknown.');
                }
                if (! in_array(DbRow::raw($check, 'held'), [true, 't', 1], true)) {
                    throw new OperationUnknown('Physical fence lost; outcome unknown.');
                }
            }

            return $work();
        } finally {
            foreach (array_reverse($acquired) as $key) {
                try {
                    if ($this->connection->getPdo() === $pdo) {
                        $this->connection->select('SELECT pg_advisory_unlock(hashtextextended(?,0))', [$key]);
                    }
                } catch (Throwable) {
                }
            }
        }
    }
}
