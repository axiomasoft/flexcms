<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Lifecycle;

use Closure;
use FlexCMS\Foundation\Modules\Data\LockToken;
use FlexCMS\Foundation\Modules\Exceptions\LifecycleLockException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Packman\Modules\Contracts\Lifecycle\LifecycleLockStrategy as PackmanLifecycleLockStrategy;
use Ramsey\Uuid\Uuid;

/**
 * PG 17 lifecycle locking strategy (K02 §3):
 * - Transactional DDL / enable / disable: pg_try_advisory_xact_lock(hashtextextended(key, 0))
 * - Non-transactional / long operations: atomic lease in sys_lifecycle_locks
 */
final readonly class LifecycleLockStrategy implements PackmanLifecycleLockStrategy
{
    public function __construct(
        private ?DatabaseManager $db = null,
        private string $locksTable = 'sys_lifecycle_locks',
    ) {}

    public function acquire(Connection $connection, string $lockKey, string $module): void
    {
        $this->acquireXactLock($connection, $lockKey);
        $this->acquireXactLock($connection, $module);
    }

    /**
     * Runs a callback inside a PostgreSQL transaction protected by pg_try_advisory_xact_lock.
     * Fails fast if the lock is currently held elsewhere.
     *
     * @template TReturn
     *
     * @param  Closure(Connection): TReturn  $fn
     * @return TReturn
     */
    public function withXactLock(string $key, Closure $fn, ?Connection $connection = null): mixed
    {
        $conn = $this->resolveConnection($connection);
        $this->assertPgsql($conn);

        return $conn->transaction(function () use ($conn, $key, $fn): mixed {
            $this->acquireXactLock($conn, $key);

            return $fn($conn);
        });
    }

    /**
     * Acquires a non-transactional lease row in sys_lifecycle_locks without race conditions.
     *
     * @param  array<string, mixed>  $meta
     */
    public function acquireLease(
        string $key,
        int $ttlSeconds,
        string $operation = 'lifecycle',
        array $meta = [],
        ?Connection $connection = null,
    ): LockToken {
        $conn = $this->resolveConnection($connection);
        $this->assertPgsql($conn);

        $ttl = max(1, $ttlSeconds);
        $ownerToken = Uuid::uuid7()->toString();
        $metaJson = json_encode($meta === [] ? new \stdClass : $meta, JSON_THROW_ON_ERROR);

        $row = $conn->selectOne(
            <<<SQL
            INSERT INTO {$this->locksTable} (lock_key, owner_token, operation, acquired_at, lease_until, heartbeat_at, meta)
            VALUES (?, ?, ?, clock_timestamp(), clock_timestamp() + make_interval(secs => ?), clock_timestamp(), ?::jsonb)
            ON CONFLICT (lock_key) DO UPDATE
               SET owner_token  = EXCLUDED.owner_token,
                   operation    = EXCLUDED.operation,
                   acquired_at  = EXCLUDED.acquired_at,
                   lease_until  = EXCLUDED.lease_until,
                   heartbeat_at = EXCLUDED.heartbeat_at,
                   meta         = EXCLUDED.meta
             WHERE {$this->locksTable}.lease_until <= clock_timestamp()
            RETURNING lock_key, owner_token, operation, acquired_at, lease_until
            SQL,
            [$key, $ownerToken, $operation, $ttl, $metaJson],
        );

        if (! is_object($row)) {
            throw new LifecycleLockException(
                LifecycleLockException::LEASE_HELD_BY_OTHER,
                "Lifecycle lease '{$key}' is currently held by another owner.",
                ['lockKey' => $key, 'operation' => $operation],
            );
        }

        return new LockToken(
            lockKey: is_string($row->lock_key ?? null) ? $row->lock_key : $key,
            ownerToken: is_string($row->owner_token ?? null) ? $row->owner_token : $ownerToken,
            operation: is_string($row->operation ?? null) ? $row->operation : $operation,
            acquiredAt: is_string($row->acquired_at ?? null) ? $row->acquired_at : '',
            leaseUntil: is_string($row->lease_until ?? null) ? $row->lease_until : '',
        );
    }

    public function heartbeat(LockToken $token, int $ttlSeconds, ?Connection $connection = null): LockToken
    {
        $conn = $this->resolveConnection($connection);
        $this->assertPgsql($conn);

        $ttl = max(1, $ttlSeconds);
        $row = $conn->selectOne(
            <<<SQL
            UPDATE {$this->locksTable}
               SET heartbeat_at = clock_timestamp(),
                   lease_until  = clock_timestamp() + make_interval(secs => ?)
             WHERE lock_key = ?
               AND owner_token = ?
               AND lease_until > clock_timestamp()
            RETURNING lock_key, owner_token, operation, acquired_at, lease_until
            SQL,
            [$ttl, $token->lockKey, $token->ownerToken],
        );

        if (! is_object($row)) {
            throw new LifecycleLockException(
                LifecycleLockException::LEASE_NOT_OWNED,
                "Cannot renew lease '{$token->lockKey}': token is expired or owned by another worker.",
                ['lockKey' => $token->lockKey, 'ownerToken' => $token->ownerToken],
            );
        }

        return new LockToken(
            lockKey: is_string($row->lock_key ?? null) ? $row->lock_key : $token->lockKey,
            ownerToken: is_string($row->owner_token ?? null) ? $row->owner_token : $token->ownerToken,
            operation: is_string($row->operation ?? null) ? $row->operation : $token->operation,
            acquiredAt: is_string($row->acquired_at ?? null) ? $row->acquired_at : $token->acquiredAt,
            leaseUntil: is_string($row->lease_until ?? null) ? $row->lease_until : '',
        );
    }

    public function releaseLease(LockToken $token, ?Connection $connection = null): bool
    {
        $conn = $this->resolveConnection($connection);
        $this->assertPgsql($conn);

        $deleted = $conn->affectingStatement(
            "DELETE FROM {$this->locksTable} WHERE lock_key = ? AND owner_token = ?",
            [$token->lockKey, $token->ownerToken],
        );

        return $deleted > 0;
    }

    private function acquireXactLock(Connection $connection, string $key): void
    {
        $this->assertPgsql($connection);

        $row = $connection->selectOne(
            'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired',
            [$key],
        );

        $acquired = is_object($row) && (($row->acquired ?? false) === true || ($row->acquired ?? null) === 't' || ($row->acquired ?? null) === 1);
        if (! $acquired) {
            throw new LifecycleLockException(
                LifecycleLockException::XACT_LOCK_UNAVAILABLE,
                "Could not acquire PostgreSQL transaction advisory lock for '{$key}'.",
                ['lockKey' => $key],
            );
        }
    }

    private function resolveConnection(?Connection $connection): Connection
    {
        if ($connection instanceof Connection) {
            return $connection;
        }
        if ($this->db instanceof DatabaseManager) {
            return $this->db->connection();
        }

        throw new LifecycleLockException(
            LifecycleLockException::UNSUPPORTED_DRIVER,
            'No database connection or DatabaseManager provided to LifecycleLockStrategy.',
        );
    }

    private function assertPgsql(Connection $connection): void
    {
        $driver = $connection->getDriverName();
        if ($driver !== 'pgsql') {
            throw new LifecycleLockException(
                LifecycleLockException::UNSUPPORTED_DRIVER,
                "PostgreSQL driver is required for lifecycle locks (got '{$driver}').",
                ['driver' => $driver],
            );
        }
    }
}
