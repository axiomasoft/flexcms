<?php

declare(strict_types=1);

namespace Flex\Schema\Execution;

use Closure;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Exceptions\SchemaLockTimeoutException;
use Flex\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use stdClass;
use WeakMap;

/**
 * Manages the outer session-level PostgreSQL advisory lock, backend PID/transaction verification,
 * reusable pre-SQL beforeExecuting connection guards, and Laravel migration event listeners.
 */
final class SchemaLockGuard
{
    /**
     * Tracks a single reusable beforeExecuting guard slot per Connection instance to avoid closure buildup.
     *
     * @var ?WeakMap<Connection, stdClass>
     */
    private static ?WeakMap $connectionGuards = null;

    public function __construct(
        private readonly DatabaseManager $db,
    ) {}

    /**
     * Acquires the outer session-level advisory lock and returns lock owner PID + wait duration.
     *
     * @return array{pid: ?int, waitMs: float, acquiredNs: int}
     *
     * @throws SchemaLockTimeoutException
     */
    public function acquire(Connection $db, SchemaPlan $plan, int $lockKey, int $lockMs): array
    {
        $db->statement("SET lock_timeout = '{$lockMs}ms'");
        $waitStartNs = (int) hrtime(true);
        try {
            $lockRow = $db->selectOne(
                'SELECT pg_advisory_lock(?, ?), pg_backend_pid() AS pid',
                [$plan->advisoryLockNamespace, $lockKey],
                false,
            );
            $acquiredNs = (int) hrtime(true);

            return [
                'pid' => is_object($lockRow) && is_numeric($lockRow->pid ?? null) ? (int) $lockRow->pid : null,
                'waitMs' => ($acquiredNs - $waitStartNs) / 1_000_000.0,
                'acquiredNs' => $acquiredNs,
            ];
        } catch (QueryException $e) {
            $this->resetSessionLockTimeout($db);
            $sqlState = is_scalar($e->errorInfo[0] ?? $e->getCode()) ? (string) ($e->errorInfo[0] ?? $e->getCode()) : '';
            if ($sqlState === '55P03') {
                throw new SchemaLockTimeoutException(
                    'lock_timeout',
                    "PostgreSQL lock timeout ({$plan->lockTimeoutMs}ms) exceeded while acquiring schema lock on '{$plan->database}'.",
                    ['connection' => $plan->connection, 'database' => $plan->database, 'schema' => $plan->schemaName, 'sqlState' => $sqlState],
                    $e,
                );
            }
            throw $e;
        }
    }

    /**
     * Releases the outer session-level advisory lock and resets lock_timeout.
     *
     * @throws SchemaLockTimeoutException
     */
    public function release(
        Connection $db,
        SchemaPlan $plan,
        int $lockKey,
        ?int $lockOwnerPid,
        bool $outerLockAcquired,
        bool $completedNormally,
    ): void {
        $unlockReturnedFalse = false;
        if ($outerLockAcquired) {
            try {
                $unlockRow = $db->selectOne(
                    'SELECT pg_advisory_unlock(?, ?) AS unlocked',
                    [$plan->advisoryLockNamespace, $lockKey],
                    false,
                );
                $unlocked = is_object($unlockRow) && isset($unlockRow->unlocked) && (bool) $unlockRow->unlocked;
                if (! $unlocked) {
                    $unlockReturnedFalse = true;
                }
            } catch (QueryException) {
                $unlockReturnedFalse = true;
            }
        }
        $this->resetSessionLockTimeout($db);
        if ($unlockReturnedFalse && $completedNormally) {
            throw new SchemaLockTimeoutException(
                'lock_session_lost',
                "Outer PostgreSQL advisory lock on '{$plan->database}' was no longer held at unlock time.",
                ['connection' => $plan->connection, 'database' => $plan->database, 'expectedPid' => $lockOwnerPid],
            );
        }
    }

    /**
     * Verifies the physical PostgreSQL backend session PID still matches the lock owner and still holds the advisory lock.
     *
     * @throws SchemaLockTimeoutException
     */
    public function assertLockSessionIntact(
        Connection $db,
        SchemaPlan $plan,
        int $lockKey,
        ?int $lockOwnerPid,
        string $stage,
    ): void {
        if ($lockOwnerPid === null) {
            return;
        }

        $row = $db->selectOne(
            "SELECT pg_backend_pid() AS pid, EXISTS (
                SELECT 1 FROM pg_locks
                WHERE locktype = 'advisory'
                  AND pid = pg_backend_pid()
                  AND classid = ?
                  AND objid = ?
                  AND objsubid = 2
                  AND granted = true
            ) AS lock_held",
            [$plan->advisoryLockNamespace, $lockKey],
            false,
        );
        $actualPid = is_object($row) && is_numeric($row->pid ?? null) ? (int) $row->pid : -1;
        $lockHeld = is_object($row) && isset($row->lock_held) && (bool) $row->lock_held;

        if ($actualPid !== $lockOwnerPid || ! $lockHeld) {
            throw new SchemaLockTimeoutException(
                'lock_session_lost',
                "PostgreSQL advisory lock ownership lost at '{$stage}' on '{$plan->database}' (owner PID {$lockOwnerPid}, current PID {$actualPid}, held=".($lockHeld ? 'true' : 'false').').',
                [
                    'stage' => $stage,
                    'database' => $plan->database,
                    'expectedPid' => $lockOwnerPid,
                    'actualPid' => $actualPid,
                    'lockHeld' => $lockHeld,
                ],
            );
        }
    }

    /** @return array{database: string, schema: string, role: string, pid: int, xactId: string} */
    public function readTransactionIdentity(Connection $db): array
    {
        $row = $db->selectOne(
            'SELECT current_database() AS db, current_schema() AS schema_name, current_user AS role_name, pg_backend_pid() AS pid, pg_current_xact_id()::text AS xid',
            [],
            false,
        );
        assert($row instanceof stdClass);

        return [
            'database' => is_string($row->db ?? null) ? $row->db : '',
            'schema' => is_string($row->schema_name ?? null) ? $row->schema_name : '',
            'role' => is_string($row->role_name ?? null) ? $row->role_name : '',
            'pid' => is_numeric($row->pid ?? null) ? (int) $row->pid : 0,
            'xactId' => is_scalar($row->xid ?? null) ? (string) $row->xid : '',
        ];
    }

    public function resetSessionLockTimeout(Connection $db): void
    {
        try {
            $db->statement('RESET lock_timeout');
        } catch (QueryException) {
            // Connection may already be closed after a forced crash.
        }
    }

    /**
     * Arms pre-SQL beforeExecuting guards on all currently open connections in DatabaseManager.
     *
     * @param  ?array<string, mixed>  $firstSplitMismatch
     * @return list<Connection>
     */
    public function armBeforeExecutingGuards(stdClass $guardState, ?array &$firstSplitMismatch): array
    {
        if (! self::$connectionGuards instanceof WeakMap) {
            self::$connectionGuards = new WeakMap;
        }

        $armed = [];
        foreach ($this->db->getConnections() as $conn) {
            $this->armSingleConnectionGuard($conn, $guardState, $firstSplitMismatch);
            $armed[] = $conn;
        }

        return $armed;
    }

    /** @param ?array<string, mixed> $firstSplitMismatch */
    public function armSingleConnectionGuard(Connection $conn, stdClass $guardState, ?array &$firstSplitMismatch): void
    {
        if (! self::$connectionGuards instanceof WeakMap) {
            self::$connectionGuards = new WeakMap;
        }
        if (! isset(self::$connectionGuards[$conn])) {
            $slot = new stdClass;
            $slot->state = null;
            $slot->onMismatch = null;
            self::$connectionGuards[$conn] = $slot;
            $conn->beforeExecuting(static function (string $query, array $bindings, Connection $connection) use ($slot): void {
                $st = $slot->state;
                if (! $st instanceof stdClass || ($st->active ?? false) !== true) {
                    return;
                }
                $allowed = $st->allowedConnection ?? null;
                if ($allowed instanceof Connection && $connection !== $allowed) {
                    if (is_callable($slot->onMismatch)) {
                        ($slot->onMismatch)([
                            'stage' => 'before_executing_foreign',
                            'connection' => $connection->getName(),
                            'sql' => preg_replace('/\s+/', ' ', trim($query)) ?? trim($query),
                        ]);
                    }
                    throw new SchemaSplitConnectionException(
                        'split_connection',
                        "Blocked SQL execution on foreign database connection '{$connection->getName()}' before reaching PostgreSQL.",
                        [
                            'foreignConnection' => $connection->getName(),
                            'allowedConnection' => $allowed->getName(),
                        ],
                    );
                }
            });
        }

        $slot = self::$connectionGuards[$conn];
        $slot->state = $guardState;
        $slot->onMismatch = static function (array $mismatch) use (&$firstSplitMismatch): void {
            $firstSplitMismatch ??= $mismatch;
        };
    }

    /** @param list<Connection> $connections */
    public function disarmBeforeExecutingGuards(array $connections): void
    {
        if (! self::$connectionGuards instanceof WeakMap) {
            return;
        }
        foreach ($connections as $conn) {
            if (isset(self::$connectionGuards[$conn])) {
                self::$connectionGuards[$conn]->state = null;
                self::$connectionGuards[$conn]->onMismatch = null;
            }
        }
    }

    /**
     * @param  callable(ConnectionEstablished): void  $connectionListener
     * @param  callable(QueryExecuted): void  $queryListener
     * @param  callable(MigrationStarted): void  $startedListener
     * @param  callable(MigrationEnded): void  $endedListener
     */
    public function attachListeners(
        mixed $events,
        callable $connectionListener,
        callable $queryListener,
        callable $startedListener,
        callable $endedListener,
    ): void {
        if (! $events instanceof Dispatcher) {
            return;
        }
        $events->listen(ConnectionEstablished::class, $connectionListener);
        $events->listen(QueryExecuted::class, $queryListener);
        $events->listen(MigrationStarted::class, $startedListener);
        $events->listen(MigrationEnded::class, $endedListener);
    }

    /**
     * @param  callable(ConnectionEstablished): void  $connectionListener
     * @param  callable(QueryExecuted): void  $queryListener
     * @param  callable(MigrationStarted): void  $startedListener
     * @param  callable(MigrationEnded): void  $endedListener
     */
    public function detachListeners(
        mixed $events,
        callable $connectionListener,
        callable $queryListener,
        callable $startedListener,
        callable $endedListener,
    ): void {
        if (! $events instanceof Dispatcher) {
            return;
        }
        $remover = Closure::bind(function (string $eventName, callable $owned): void {
            if (! isset($this->listeners[$eventName]) || ! is_array($this->listeners[$eventName])) {
                return;
            }
            $filtered = array_values(array_filter(
                $this->listeners[$eventName],
                static fn (mixed $listener): bool => $listener !== $owned,
            ));
            if ($filtered === []) {
                unset($this->listeners[$eventName]);
            } else {
                $this->listeners[$eventName] = $filtered;
            }
        }, $events, Dispatcher::class);

        if (! $remover instanceof Closure) {
            return;
        }

        foreach ([
            ConnectionEstablished::class => $connectionListener,
            QueryExecuted::class => $queryListener,
            MigrationStarted::class => $startedListener,
            MigrationEnded::class => $endedListener,
        ] as $eventName => $owned) {
            $remover($eventName, $owned);
        }
    }
}
