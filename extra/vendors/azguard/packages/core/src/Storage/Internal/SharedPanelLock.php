<?php

declare(strict_types=1);

namespace AzGuard\Storage\Internal;

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Panels\Reads;
use Fiber;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;

/**
 * @internal PostgreSQL holds this row lock until the host commits or rolls back the acquiring savepoint.
 * Every grant mutation locks the same row FOR UPDATE before touching assignments. Several independent host
 * writers can therefore recheck authorization concurrently, while revocations wait for those writers to finish.
 */
#[Internal]
final readonly class SharedPanelLock
{
    /** @param Fiber<mixed, mixed, mixed, mixed>|null $fiber */
    private function __construct(
        public string $panel,
        private string $prefix,
        private string $identity,
        private ?Fiber $fiber,
    ) {}

    public static function acquire(Storage $storage, Connection $connection, string $panel, Reads $reads): self
    {
        if ($connection->getDriverName() !== 'pgsql' || $reads !== Reads::Primary || $storage->hasTransactionInitializer()) {
            throw self::invalid('Shared reads require a PostgreSQL primary with no separate transaction initializer.');
        }

        $prefix = $connection->getTablePrefix().$storage->prefix();
        $identity = self::identity($connection, $prefix);
        $locked = $connection->table($storage->prefix().'panel_state')->useWritePdo()
            ->where('panel', $panel)->sharedLock()->first(['panel']);

        // An absent row cannot fence concurrent creation. Only a grant mutation may initialize the panel.
        if ($locked === null) {
            throw self::invalid('Shared reads require an initialized panel state.');
        }

        return new self($panel, $prefix, $identity, Fiber::getCurrent());
    }

    public function sameHost(self $other): bool
    {
        return $this->identity === $other->identity && $this->fiber === $other->fiber;
    }

    public function confirm(Connection $connection): void
    {
        if ($this->identity !== self::identity($connection, $this->prefix)) {
            throw self::invalid('The PostgreSQL transaction, role or schema of a shared read changed.');
        }
    }

    private static function identity(Connection $connection, string $prefix): string
    {
        // Reading our own writes would let a tentative grant authorize the host operation. Even a nested
        // change whose savepoint was committed retains its relation write lock until the outer commit.
        $identity = $connection->scalar(<<<'SQL'
            SELECT pg_catalog.json_build_array(pg_catalog.pg_current_xact_id()::text, current_user, pg_catalog.current_schemas(true))::text
            WHERE pg_catalog.current_setting('transaction_isolation') = 'read committed'
              AND pg_catalog.current_setting('transaction_read_only') = 'off'
              AND NOT pg_catalog.pg_is_in_recovery()
              AND NOT EXISTS (
                SELECT 1 FROM pg_catalog.pg_locks AS l
                JOIN pg_catalog.pg_class AS t ON t.oid = l.relation
                WHERE l.pid = pg_catalog.pg_backend_pid() AND l.granted
                  AND l.mode IN ('RowExclusiveLock', 'ShareRowExclusiveLock', 'ExclusiveLock', 'AccessExclusiveLock')
                  AND t.relname IN (?, ?, ?, ?, ?, ?)
              )
            SQL, [
            $prefix.'panel_state', $prefix.'subject_revisions', $prefix.'role_grants',
            $prefix.'permission_grants', $prefix.'permissions', $prefix.'storage_state',
        ], false);

        if (! is_string($identity)) {
            throw self::invalid('Shared reads require a read-write READ COMMITTED transaction without authority writes.');
        }

        return $identity;
    }

    private static function invalid(string $message): InvalidConfigurationException
    {
        return InvalidConfigurationException::failing('authority_transaction', $message);
    }
}
