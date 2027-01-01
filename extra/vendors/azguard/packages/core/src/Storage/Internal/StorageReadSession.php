<?php

declare(strict_types=1);

namespace AzGuard\Storage\Internal;

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Kernel\Grammar\PermissionGrammar;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Reads;
use AzGuard\Panels\TransactionReads;
use AzGuard\Storage\Internal\Schema\HostKeyColumns;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use JsonException;
use Packman\Attributes\Internal;
use PDO;
use PDOException;
use Throwable;

/** @internal One consumed authority fence, including schema validation, on one pinned PDO. */
#[Internal]
final class StorageReadSession
{
    private readonly Connection $sourceConnection;

    private ?Connection $clonedConnection = null;

    private readonly PDO $pdo;

    private bool $schemaChecked = false;

    private readonly ?AuthorityTransaction $transaction;

    private readonly ?AuthorityReadBaseline $baseline;

    private readonly ?string $baselineIdentity;

    private bool $inSnapshot = false;

    private ?string $cachedAuthorityIdentity = null;

    /** @param Closure(string, ?string): Model $models */
    public function __construct(
        private readonly Storage $storage,
        private readonly Reads $reads,
        private readonly Closure $models,
        private readonly ?string $panel = null,
        ?TransactionReads $sharedTransactionReads = null,
    ) {
        if ($panel !== null) {
            PermissionGrammar::assertPanelId($panel);
        }
        $authority = $storage->connection();
        $this->sourceConnection = $authority;
        $transaction = $storage->authorityTransaction();
        $this->baseline = app()->bound(AuthorityReadBaseline::class) ? app(AuthorityReadBaseline::class) : null;
        $this->baselineIdentity = $this->baseline?->identity($storage);
        $this->transaction = $transaction === null && $this->baselineIdentity === null && $sharedTransactionReads !== null
            && $panel !== null && $authority->transactionLevel() > 0
            ? AuthorityTransaction::share($storage, $authority, $panel, $reads, $sharedTransactionReads)
            : $transaction;
        $this->assertNoTransaction();

        // A connection closed by DB::disconnect() (before a fork, between Octane requests) reopens as a query would.
        if ($authority->getRawPdo() === null) {
            $authority->reconnect();
        }
        $pdo = $this->transaction !== null || $this->baselineIdentity !== null || $reads === Reads::Primary ? $authority->getPdo() : $authority->getRawReadPdo();

        if ($reads === Reads::Default && $pdo === null) {
            if ($authority->getConfig('read') !== null) {
                throw InvalidConfigurationException::failing('authority_read', 'Configured authority read route has no PDO.');
            }
            // An unsplit connection has one configured route for both kinds of reads.
            $pdo = $authority->getPdo();
        }

        if ($pdo instanceof Closure) {
            $pdo = $pdo();

            if ($pdo instanceof PDO) {
                $authority->setReadPdo($pdo);
            }
        }

        if (! $pdo instanceof PDO) {
            throw InvalidConfigurationException::failing('authority_read', 'Authority read route did not resolve a PDO.');
        }
        $this->pdo = $pdo;
        $this->assertNoTransaction($pdo);
    }

    /**
     * Drops the pinned handle from the private connection when the session ends. Since Laravel 12 a cloned connection
     * and its grammar reference each other, so the clone is only freed by the cycle collector; until then it would keep
     * the PDO, and with it the server connection, open after the host closed it with `DB::disconnect()` (before a fork,
     * between Octane requests, at the end of a test). Batch owners explicitly release their session references in
     * finally: a batch and its observer frames can otherwise retain the session through a cycle.
     */
    public function __destruct()
    {
        $this->clonedConnection?->setPdo(null)->setReadPdo(null);
    }

    private function pinnedConnection(): Connection
    {
        if ($this->clonedConnection !== null) {
            return $this->clonedConnection;
        }

        $this->assertIsolation();
        $connection = clone $this->sourceConnection;
        $connection->setPdo($this->pdo)->setReadPdo($this->pdo);
        $connection->setReconnector(static function (): never {
            throw InvalidConfigurationException::failing('authority_read', 'A pinned authority read cannot reconnect during its fence.');
        });

        return $this->clonedConnection = $connection;
    }

    /**
     * Whether reads can run in a read-only snapshot transaction on the pinned handle: no transaction of the package
     * (tentative authority) or of a test baseline is open there. Those keep their own handling.
     */
    public function canSnapshot(): bool
    {
        return $this->transaction === null && $this->baselineIdentity === null && ! $this->inSnapshot;
    }

    public function panel(): ?string
    {
        return $this->panel;
    }

    public function contextIdentity(): string
    {
        if (! $this->storage->hasTransactionInitializer()) {
            return 'plain';
        }

        return IdentityCodec::compose([spl_object_id($this->storage), $this->panel]);
    }

    /**
     * Runs `$read` in one read-only snapshot transaction on the pinned PDO (audits/2026-10-09-consistency-design.md,
     * step 2), so every row it reads belongs to one committed state:
     *
     * - PostgreSQL: REPEATABLE READ READ ONLY, one snapshot from the first statement
     *   (https://www.postgresql.org/docs/16/transaction-iso.html);
     * - MySQL/MariaDB: SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, then START TRANSACTION READ ONLY: a consistent
     *   read view (https://dev.mysql.com/doc/refman/8.4/en/innodb-consistent-read.html);
     * - SQLite: BEGIN DEFERRED; a read transaction sees one snapshot (https://sqlite.org/isolation.html). Without WAL a
     *   writer waits for the reader to finish; the doctor warns about it, WAL is never enabled here.
     *
     * `$read` reads plain rows and may look up cached contributions: no model hydration, policy or hook runs inside. The transaction is
     * committed after `$read` returns and rolled back when it throws; when that cleanup fails the connection is
     * disconnected (never reused in an unknown transaction state, never reconnected here).
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @param  list<self>  $participants  logical sessions sharing this physical handle
     * @return T
     */
    public function snapshot(Closure $read, array $participants = [], ?string $panel = null): mixed
    {
        $this->assertIsolation();
        $sessions = [spl_object_id($this) => $this];
        foreach ($participants as $session) {
            $sessions[spl_object_id($session)] = $session;
        }
        $context = $this->contextIdentity();
        foreach ($sessions as $session) {
            if (! $session->canSnapshot() || $session->pdo !== $this->pdo) {
                throw InvalidConfigurationException::failing('authority_transaction', 'Snapshot participants need the same handle without an open transaction.');
            }

            if ($session->contextIdentity() !== $context) {
                throw InvalidConfigurationException::failing('authority_transaction', 'Snapshot participants cannot mix distinct transaction initializer contexts.');
            }
            $session->assertNoTransaction($session->pdo);
        }
        $connection = $this->pinnedConnection();
        $driver = $connection->getDriverName();
        match ($driver) {
            'pgsql' => $this->pdo->exec('START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY'),
            'mysql', 'mariadb' => $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false ? false : $this->pdo->exec('START TRANSACTION READ ONLY'),
            'sqlite' => $this->pdo->exec('BEGIN DEFERRED'),
            default => throw InvalidConfigurationException::failing('authority_read', 'Snapshot reads are not supported on driver '.$driver.'.'),
        };
        foreach ($sessions as $session) {
            $session->inSnapshot = true;
        }
        $committed = false;

        try {
            if ($this->storage->hasTransactionInitializer()) {
                $this->storage->initializeTransactionContext($connection, $panel ?? $this->panel);
            }

            $result = $read();
            foreach ($sessions as $session) {
                $session->assertOwnSnapshot();
            }
            $this->pdo->exec('COMMIT');
            $committed = true;

            return $result;
        } finally {
            foreach ($sessions as $session) {
                $session->inSnapshot = false;
            }

            try {
                if (! $committed && self::transactionOpen($this->pdo)) {
                    $this->pdo->exec('ROLLBACK');
                }
            } catch (Throwable) {
                // Reported by the discard below; the original exception of the read stays the one thrown.
            }

            if (self::transactionOpen($this->pdo)) {
                $this->sourceConnection->disconnect();
            }
        }
    }

    public function table(string $base): Builder
    {
        $this->assertNoTransaction($this->pdo);

        return $this->pinnedConnection()->table($this->storage->prefix().$base);
    }

    public function query(): Builder
    {
        $this->assertNoTransaction($this->pdo);

        return $this->pinnedConnection()->query();
    }

    /** Stable route namespace; credentials are never retained in a cache entry. */
    public function authorityIdentity(): string
    {
        return $this->cachedAuthorityIdentity ??= $this->storage->authorityIdentityFor(
            $this->sourceConnection,
            $this->reads,
            $this->baselineIdentity,
        );
    }

    /** Request memo is also tied to the currently resolved physical handle. */
    public function handleIdentity(): int
    {
        return spl_object_id($this->pdo);
    }

    public function transaction(): ?AuthorityTransaction
    {
        $this->assertUsable();

        return $this->transaction;
    }

    public function confirm(): void
    {
        $this->assertUsable();

        if ($this->transaction?->shared !== null) {
            $this->transaction->shared->confirm($this->sourceConnection);
            $this->transaction->assertActive();
        }
    }

    public function assertUsable(): void
    {
        $this->assertNoTransaction($this->pdo);
    }

    /** @internal Ensures storage_state matches inside a snapshot when a transaction context initializer is configured. */
    public function ensureSchema(): void
    {
        if ($this->schemaChecked) {
            $this->assertUsable();

            return;
        }
        $this->inContextSnapshot(function (): void {
            $this->assertSchema();
        });
    }

    public function model(string $kind, ?string $class = null): Model
    {
        $model = ($this->models)($kind, $class);
        $this->ensureSchema();

        return $model;
    }

    private function assertPanel(string $panel): void
    {
        PermissionGrammar::assertPanelId($panel);
        $this->storage->authorityTransaction($panel);

        if ($this->transaction?->shared !== null && $this->transaction->shared->panel !== $panel) {
            throw InvalidConfigurationException::failing('authority_transaction', 'The shared lock belongs to another panel.');
        }
    }

    public function state(string $panel): ?PanelState
    {
        $this->assertPanel($panel);

        return $this->inContextSnapshot(function () use ($panel): ?PanelState {
            $this->assertSchema();
            $row = $this->table('panel_state')->where('panel', $panel)->first();

            return $row === null ? null : PanelState::fromRow($row);
        }, $panel);
    }

    /**
     * The panel state and the revision of one subject in one statement: `panel_state` LEFT JOIN `subject_revisions`
     * (a missing revision row is revision 0). A cache hit takes its observed state from this statement, never from the
     * cache entry (audits/2026-10-09-consistency-design.md, step 4).
     *
     * @return array{?PanelState, int}
     */
    public function observed(string $panel, string $subjectType, string $subjectId): array
    {
        $this->assertPanel($panel);

        return $this->inContextSnapshot(function () use ($panel, $subjectType, $subjectId): array {
            $this->assertSchema();
            $boundId = HostKeyColumns::bound($this->storage->hostKeys(), $subjectId);
            $row = $this->table('panel_state as ps')
                ->leftJoin($this->storage->prefix().'subject_revisions as sr', static function (JoinClause $join) use ($subjectType, $boundId): void {
                    $join->on('sr.panel', '=', 'ps.panel')->where('sr.subject_type', '=', $subjectType)->where('sr.subject_id', '=', $boundId);
                })
                ->where('ps.panel', $panel)
                ->first(['ps.panel', 'ps.version', 'ps.incarnation', 'ps.updated_at', 'ps.epoch', 'sr.revision']);

            return $row === null ? [null, 0] : [PanelState::fromRow($row), Narrow::int($row->revision ?? 0, 'subject_revisions.revision')];
        }, $panel);
    }

    /**
     * Subject ids per IN list of {@see observedMany()}: below the bound-parameter limit of every supported driver
     * (SQLite before 3.32 allows 999, PostgreSQL and MySQL 65535) with room for the other bindings of the statement.
     */
    public const int OBSERVED_CHUNK = 500;

    /**
     * The panel state and the revisions of many subjects of one type: the statement of {@see observed()} with an IN
     * list, one statement per {@see OBSERVED_CHUNK} subjects. Inside one snapshot every chunk sees the same state
     * (audits/2026-10-09-consistency-design.md, step 5).
     *
     * @param  list<string>  $subjectIds
     * @return array{?PanelState, array<string, int>} revisions by subject id; a missing id is revision 0
     */
    public function observedMany(string $panel, string $subjectType, array $subjectIds): array
    {
        $this->assertPanel($panel);

        return $this->inContextSnapshot(function () use ($panel, $subjectType, $subjectIds): array {
            $this->assertSchema();
            [$state, $revisions] = [null, []];
            foreach (array_chunk(array_values(array_unique($subjectIds)), self::OBSERVED_CHUNK) as $chunk) {
                $chunk = array_map(fn (string $id): int|string => HostKeyColumns::bound($this->storage->hostKeys(), $id), $chunk);
                $rows = $this->table('panel_state as ps')
                    ->leftJoin($this->storage->prefix().'subject_revisions as sr', static function (JoinClause $join) use ($subjectType, $chunk): void {
                        $join->on('sr.panel', '=', 'ps.panel')->where('sr.subject_type', '=', $subjectType)->whereIn('sr.subject_id', $chunk);
                    })
                    ->where('ps.panel', $panel)
                    ->get(['ps.panel', 'ps.version', 'ps.incarnation', 'ps.updated_at', 'ps.epoch', 'sr.subject_id', 'sr.revision']);
                foreach ($rows as $row) {
                    $state ??= PanelState::fromRow($row);

                    if ($row->subject_id !== null) {
                        $revisions[Narrow::string($row->subject_id, 'subject_revisions.subject_id')] = Narrow::int($row->revision, 'subject_revisions.revision');
                    }
                }
            }

            return [$state, $revisions];
        }, $panel);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function inContextSnapshot(Closure $read, ?string $panel = null): mixed
    {
        if ($this->canSnapshot() && $this->storage->hasTransactionInitializer()) {
            return $this->snapshot($read, panel: $panel);
        }

        return $read();
    }

    /**
     * @internal The real transaction state of a PDO handle.
     *
     * Before PHP 8.4 `PDO::inTransaction()` of pdo_sqlite only mirrors the flag that `PDO::beginTransaction()` sets:
     * after `exec('BEGIN')` it stays false while SQLite is inside a transaction, and after a raw `exec('COMMIT')` of a
     * `beginTransaction()` it stays true. PHP 8.4 asks SQLite itself (`sqlite3_get_autocommit`); pdo_pgsql and
     * pdo_mysql ask the server on every supported version. SQLite has no query for its transaction state, so on the
     * one handle that lies a second `BEGIN` is the probe: it is refused exactly while a transaction is open.
     */
    public static function transactionOpen(PDO $pdo): bool
    {
        if (PHP_VERSION_ID >= 80400 || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return $pdo->inTransaction();
        }

        try {
            $started = $pdo->exec('BEGIN');
        } catch (PDOException $exception) {
            return str_contains($exception->getMessage(), 'within a transaction') ? true : throw $exception;
        }

        if ($started === false) {
            $message = $pdo->errorInfo()[2] ?? null;

            return is_string($message) && str_contains($message, 'within a transaction');
        }
        $pdo->exec('ROLLBACK');

        return false;
    }

    /** The snapshot transaction on the pinned PDO is still the one this session opened. */
    private function assertOwnSnapshot(): void
    {
        if (! self::transactionOpen($this->pdo) || $this->sourceConnection->transactionLevel() > 0) {
            throw InvalidConfigurationException::failing('authority_transaction', 'The snapshot read was ended or joined by another transaction.');
        }
    }

    private function assertNoTransaction(?PDO $readPdo = null): void
    {
        if ($this->inSnapshot) {
            $this->assertOwnSnapshot();

            return;
        }
        $connection = $this->sourceConnection;
        $write = $connection->getRawPdo();

        if ($this->transaction !== null) {
            $this->transaction->assertActive();

            $registered = $this->transaction->shared === null ? $this->transaction : null;

            if ($this->storage->authorityTransaction() !== $registered || ($readPdo !== null && $readPdo !== $write)) {
                throw InvalidConfigurationException::failing('authority_transaction', 'Tentative authority must use the registered root write handle.');
            }

            return;
        }

        if ($this->baselineIdentity !== null) {
            if ($this->baseline?->identity($this->storage) !== $this->baselineIdentity || ($readPdo !== null && $readPdo !== $write)) {
                throw InvalidConfigurationException::failing('authority_transaction', 'The isolated authority baseline or its write handle has changed.');
            }

            return;
        }

        if ($connection->transactionLevel() > 0 || ($write instanceof PDO && self::transactionOpen($write))
            || ($readPdo !== null && self::transactionOpen($readPdo))) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Consumed authority reads cannot run inside an unrecognized transaction.');
        }
    }

    /** Shared-cache SQLite can expose another connection's dirty rows even inside BEGIN. */
    private function assertIsolation(): void
    {
        if ($this->sourceConnection->getDriverName() !== 'sqlite') {
            return;
        }
        $mode = $this->pdo->query('PRAGMA read_uncommitted');

        if ($mode === false || ! in_array($mode->fetchColumn(), [0, '0'], true)) {
            throw InvalidConfigurationException::failing('authority_read', 'SQLite authority reads require read_uncommitted=0.');
        }
    }

    private function assertSchema(): void
    {
        $this->assertNoTransaction($this->pdo);

        if ($this->schemaChecked) {
            return;
        }

        $contextFingerprint = $this->authorityIdentity().'|'.$this->contextIdentity();

        if ($this->storage->isReadPdoVerified($this->pdo, $contextFingerprint)) {
            $this->schemaChecked = true;

            return;
        }

        $expected = $this->storage->schema();

        try {
            $found = StoredSchema::decoded($this->table('storage_state')->where('id', 1)->first());
        } catch (QueryException|JsonException $error) {
            StoredSchema::unreadable($this->storage->id(), $expected, $error);
        }

        StoredSchema::matches($this->storage->id(), $expected, $found);
        $this->schemaChecked = true;
        $this->storage->markReadPdoVerified($this->pdo, $contextFingerprint);
    }
}
