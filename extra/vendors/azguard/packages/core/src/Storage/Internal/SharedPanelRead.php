<?php

declare(strict_types=1);

namespace AzGuard\Storage\Internal;

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Panels\Reads;
use AzGuard\Panels\TransactionReads;
use Fiber;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;

/** @internal A host transaction either orders writes against revocation or reads an immutable snapshot. */
#[Internal]
final readonly class SharedPanelRead
{
    /** @param Fiber<mixed, mixed, mixed, mixed>|null $fiber */
    private function __construct(
        public string $panel,
        private string $prefix,
        private TransactionReads $mode,
        private string $identity,
        private ?Fiber $fiber,
    ) {}

    public static function acquire(Storage $storage, Connection $connection, string $panel, Reads $reads, TransactionReads $allowed): self
    {
        if ($connection->getDriverName() !== 'pgsql' || $reads !== Reads::Primary || $storage->hasTransactionInitializer()) {
            throw self::invalid('Shared reads require a PostgreSQL primary with no separate transaction initializer.');
        }

        $read = self::capture($connection, $connection->getTablePrefix().$storage->prefix(), $panel);

        if ($allowed !== TransactionReads::LockedOrSnapshot && $read->mode !== $allowed) {
            throw self::invalid('The host transaction mode is not enabled for this source.');
        }

        $query = $connection->table($storage->prefix().'panel_state')->useWritePdo()->where('panel', $panel);

        if ($read->mode === TransactionReads::Locked) {
            // Grant mutations lock this row FOR UPDATE. PostgreSQL holds our shared lock until the
            // host commits or rolls back the acquiring savepoint. Immutable snapshots need no lock.
            $query->sharedLock();
        }

        if ($query->first(['panel']) === null) {
            throw self::invalid('Shared reads require an initialized panel state.');
        }

        return $read;
    }

    public function sameHost(self $other): bool
    {
        return $this->identity === $other->identity && $this->mode === $other->mode && $this->fiber === $other->fiber;
    }

    public function confirm(Connection $connection): void
    {
        if (! $this->sameHost(self::capture($connection, $this->prefix, $this->panel))) {
            throw self::invalid('The PostgreSQL transaction, role or schema of a shared read changed.');
        }
    }

    private static function capture(Connection $connection, string $prefix, string $panel): self
    {
        // PostgreSQL exposes the backend's virtual transaction lock even for read-only work. Using
        // it avoids allocating a permanent transaction ID on each query. A committed savepoint that
        // wrote authority still holds a relation write lock until its root finishes.
        $state = $connection->selectOne(<<<'SQL'
            WITH own_locks AS MATERIALIZED (
                SELECT locktype, virtualxid, relation, mode
                FROM pg_catalog.pg_locks
                WHERE pid = pg_catalog.pg_backend_pid() AND granted
            )
            SELECT pg_catalog.json_build_array(pg_catalog.pg_backend_pid(), virtualxid, current_user, pg_catalog.current_schemas(true))::text AS identity,
                   CASE
                     WHEN pg_catalog.current_setting('transaction_isolation') = 'read committed'
                      AND pg_catalog.current_setting('transaction_read_only') = 'off' THEN ?::text
                     WHEN pg_catalog.current_setting('transaction_isolation') = 'repeatable read'
                      AND pg_catalog.current_setting('transaction_read_only') = 'on' THEN ?::text
                   END AS mode
            FROM own_locks
            WHERE locktype = 'virtualxid' AND mode = 'ExclusiveLock' AND virtualxid IS NOT NULL
              AND NOT pg_catalog.pg_is_in_recovery()
              AND NOT EXISTS (
                SELECT 1 FROM own_locks AS l
                JOIN pg_catalog.pg_class AS t ON t.oid = l.relation
                WHERE l.mode IN ('RowExclusiveLock', 'ShareRowExclusiveLock', 'ExclusiveLock', 'AccessExclusiveLock')
                  AND t.relname IN (?, ?, ?, ?, ?, ?)
              )
            SQL, [
            TransactionReads::Locked->value, TransactionReads::Snapshot->value,
            $prefix.'panel_state', $prefix.'subject_revisions', $prefix.'role_grants',
            $prefix.'permission_grants', $prefix.'permissions', $prefix.'storage_state',
        ], false);

        if (! is_object($state) || ! is_string($state->identity ?? null) || ! is_string($state->mode ?? null)) {
            throw self::invalid('Shared reads require a supported primary transaction without authority writes.');
        }
        $mode = match ($state->mode) {
            TransactionReads::Locked->value => TransactionReads::Locked,
            TransactionReads::Snapshot->value => TransactionReads::Snapshot,
            default => throw self::invalid('Unexpected PostgreSQL transaction mode.'),
        };

        return new self($panel, $prefix, $mode, $state->identity, Fiber::getCurrent());
    }

    private static function invalid(string $message): InvalidConfigurationException
    {
        return InvalidConfigurationException::failing('authority_transaction', $message);
    }
}
