<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Consumer;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;

/**
 * Manages table-backed worker leases over `<schema>.worker_leases` using PostgreSQL `clock_timestamp()`
 * and monotonic fencing tokens — zero session advisory locks.
 */
final readonly class WorkerLeaseManager
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    public function __construct(private string $schema = 'integration')
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid lease schema "%s".', $this->schema));
        }
    }

    public function acquire(
        ConnectionInterface $db,
        string $leaseKey,
        string $holderId,
        int $ttlSeconds = 30,
    ): ?WorkerLease {
        if ($leaseKey === '' || $holderId === '' || $ttlSeconds < 1) {
            throw new InvalidArgumentException('Worker lease key, holderId, and positive TTL are required.');
        }

        $qSchema = '"'.$this->schema.'"';
        $row = $db->selectOne(
            "SELECT lease_key, holder_id, fencing_token, lease_version, lease_token, expires_at
               FROM {$qSchema}.acquire_worker_lease_v1(CAST(? AS text), CAST(? AS text), CAST(? AS integer))",
            [$leaseKey, $holderId, $ttlSeconds],
            false,
        );

        return self::hydrate($row);
    }

    public function renew(ConnectionInterface $db, WorkerLease $lease, int $ttlSeconds = 30): ?WorkerLease
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Worker lease renewal TTL must be >= 1 second.');
        }

        $qSchema = '"'.$this->schema.'"';
        $row = $db->selectOne(
            "SELECT lease_key, holder_id, fencing_token, lease_version, lease_token, expires_at
               FROM {$qSchema}.renew_worker_lease_v1(CAST(? AS text), CAST(? AS text), CAST(? AS bigint), CAST(? AS integer))",
            [$lease->leaseKey, $lease->holderId, $lease->fencingToken, $ttlSeconds],
            false,
        );

        return self::hydrate($row);
    }

    public function release(ConnectionInterface $db, WorkerLease $lease): bool
    {
        $qSchema = '"'.$this->schema.'"';
        $row = $db->selectOne(
            "SELECT {$qSchema}.release_worker_lease_v1(CAST(? AS text), CAST(? AS text), CAST(? AS bigint)) AS released",
            [$lease->leaseKey, $lease->holderId, $lease->fencingToken],
            false,
        );

        return self::toBool($row, 'released');
    }

    public function isFenceValid(ConnectionInterface $db, WorkerLease $lease): bool
    {
        $qSchema = '"'.$this->schema.'"';
        $row = $db->selectOne(
            "SELECT {$qSchema}.verify_worker_lease_v1(CAST(? AS text), CAST(? AS bigint)) AS valid",
            [$lease->leaseKey, $lease->fencingToken],
            false,
        );

        return self::toBool($row, 'valid');
    }

    /**
     * Canonical SQL EXISTS fence predicate executed against `<schema>.worker_leases`.
     */
    public static function sqlFencePredicate(string $schema = 'integration'): string
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid lease schema "%s".', $schema));
        }

        return sprintf(
            'EXISTS (SELECT 1 FROM "%s".worker_leases wl WHERE wl.lease_key = ? AND wl.fencing_token = ? AND wl.expires_at > pg_catalog.clock_timestamp())',
            $schema,
        );
    }

    private static function hydrate(mixed $row): ?WorkerLease
    {
        if ($row === null) {
            return null;
        }

        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
        $leaseKey = $data['lease_key'] ?? null;
        $holderId = $data['holder_id'] ?? null;
        $fencingToken = $data['fencing_token'] ?? null;
        $leaseVersion = $data['lease_version'] ?? $fencingToken;
        $leaseToken = $data['lease_token'] ?? null;
        $expiresAt = $data['expires_at'] ?? null;

        if (! is_string($leaseKey) || ! is_string($holderId) || ! is_numeric($fencingToken)
            || ! is_numeric($leaseVersion) || ! is_string($leaseToken) || ! is_string($expiresAt)
        ) {
            return null;
        }

        return new WorkerLease(
            leaseKey: $leaseKey,
            holderId: $holderId,
            fencingToken: (int) $fencingToken,
            leaseVersion: (int) $leaseVersion,
            leaseToken: $leaseToken,
            expiresAtRaw: $expiresAt,
        );
    }

    private static function toBool(mixed $row, string $column): bool
    {
        $val = match (true) {
            is_array($row) => $row[$column] ?? null,
            $row instanceof stdClass => $row->{$column} ?? null,
            default => null,
        };

        return $val === true || $val === 1 || $val === '1' || $val === 't';
    }
}
