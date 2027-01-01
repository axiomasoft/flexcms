<?php

declare(strict_types=1);

namespace AzGuard\Storage\Internal;

use AzGuard\Contracts\Storage\TransactionContextInitializer;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Storage\StorageMismatchException;
use AzGuard\Exceptions\Storage\UnsupportedDirectWriteException;
use AzGuard\Kernel\Grammar\PermissionGrammar;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Panels\Reads;
use AzGuard\Panels\TransactionReads;
use AzGuard\Storage\Internal\Schema\HostKeyColumns;
use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Attributes\Connection as ModelConnection;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Packman\Attributes\Internal;
use PDO;
use ReflectionClass;
use stdClass;
use Throwable;
use WeakMap;

use function Illuminate\Support\enum_value;

/**
 * A configured physical storage or a registry-managed private storage.
 */
#[Internal]
final class Storage
{
    /** 2: subject revisions and the panel epoch (audits/2026-10-09-consistency-design.md, step 3). */
    public const int SCHEMA_VERSION = 2;

    use DetectsConcurrencyErrors;

    /** @var array<string, PanelState> */
    private array $locked = [];

    private ?StorageMutation $current = null;

    private ?AuthorityTransaction $authorityTransaction = null;

    /** @var WeakMap<DatabaseTransactionRecord, SharedPanelRead>|null */
    private ?WeakMap $sharedReadRoots = null;

    private ?Connection $pinnedConnection = null;

    private const int MAX_CHECKED_CONNECTIONS = 128;

    /** @var array<string, true> */
    private array $checkedConnections = [];

    /** @var WeakMap<PDO, array<string, true>> */
    private WeakMap $verifiedReadPdos;

    /** @var WeakMap<Connection, array<string, array{name: ?string, prefix: string, config: mixed, identity: string}>> */
    private WeakMap $authorityIdentities;

    /** @var array<string, array{table: string, connections: list<mixed>}> */
    private array $validatedModels = [];

    /**
     * @param  (?Closure(): Connection)|null  $connectionResolver
     * @param  TransactionContextInitializer|(Closure(): TransactionContextInitializer)|null  $transactionInitializer
     * @param  ?class-string  $connectionResolverClass
     * @param  array<string, class-string>  $defaultModels
     */
    public function __construct(
        private readonly string $id,
        private readonly ?Connection $staticConnection,
        private readonly string $prefix = 'azg_',
        private readonly string $hostKeys = 'string',
        private readonly ?Closure $connectionResolver = null,
        private readonly TransactionContextInitializer|Closure|null $transactionInitializer = null,
        private readonly ?string $connectionResolverClass = null,
        private readonly array $defaultModels = [],
    ) {
        if (preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $id) !== 1
            || preg_match('/\A([a-z][a-z0-9_]{0,19})?\z/', $prefix) !== 1) {
            throw InvalidConfigurationException::failing('storage', 'Invalid storage identity or prefix.');
        }

        if (! in_array($hostKeys, ['string', 'bigint', 'uuid', 'ulid'], true)) {
            throw InvalidConfigurationException::failing('host_keys', 'Invalid host key type.');
        }

        if ($staticConnection === null && $connectionResolver === null) {
            throw InvalidConfigurationException::failing('storage', 'Storage requires a connection or connection resolver.');
        }

        /** @var WeakMap<PDO, array<string, true>> $verifiedReadPdos */
        $verifiedReadPdos = new WeakMap;
        $this->verifiedReadPdos = $verifiedReadPdos;

        /** @var WeakMap<Connection, array<string, array{name: ?string, prefix: string, config: mixed, identity: string}>> $authorityIdentities */
        $authorityIdentities = new WeakMap;
        $this->authorityIdentities = $authorityIdentities;
    }

    /** @internal */
    public function authorityIdentityFor(Connection $connection, Reads $reads, ?string $baselineIdentity): string
    {
        $key = $reads->value."\0".($baselineIdentity ?? '');
        $name = $connection->getName();
        $prefix = $connection->getTablePrefix();
        $config = $connection->getConfig();
        $cached = $this->authorityIdentities[$connection][$key] ?? null;

        if ($cached !== null && $cached['name'] === $name && $cached['prefix'] === $prefix && $cached['config'] === $config) {
            return $cached['identity'];
        }

        $connectionName = $name ?? $this->connectionName();
        $routeConfig = array_intersect_key(
            is_array($config) ? $config : [],
            array_flip(['driver', 'database', 'host', 'port', 'unix_socket', 'read', 'write', 'search_path', 'schema', 'prefix']),
        );
        ksort($routeConfig, SORT_STRING);

        $identity = [
            $this->id,
            $connectionName,
            $this->prefix,
            $this->hostKeys,
            $reads->value,
            $prefix,
            json_encode($routeConfig, JSON_THROW_ON_ERROR),
        ];

        if ($baselineIdentity !== null) {
            $identity[] = $baselineIdentity;
        }

        $digest = IdentityCodec::digest($identity);
        $entries = $this->authorityIdentities[$connection] ?? [];
        $entries[$key] = ['name' => $name, 'prefix' => $prefix, 'config' => $config, 'identity' => $digest];
        $this->authorityIdentities[$connection] = $entries;

        return $digest;
    }

    /** @internal */
    public function isReadPdoVerified(PDO $pdo, string $contextFingerprint): bool
    {
        return isset($this->verifiedReadPdos[$pdo][$contextFingerprint]);
    }

    /** @internal */
    public function markReadPdoVerified(PDO $pdo, string $contextFingerprint): void
    {
        $entries = $this->verifiedReadPdos[$pdo] ?? [];
        $entries[$contextFingerprint] = true;
        $this->verifiedReadPdos[$pdo] = $entries;
    }

    public function isDynamic(): bool
    {
        return $this->connectionResolver !== null;
    }

    /** @return ?class-string */
    public function connectionResolverClass(): ?string
    {
        return $this->connectionResolverClass;
    }

    public function hasTransactionInitializer(): bool
    {
        return $this->transactionInitializer !== null;
    }

    public function initializeTransactionContext(ConnectionInterface $connection, ?string $panel = null): void
    {
        if ($this->transactionInitializer === null) {
            return;
        }

        $initializer = $this->transactionInitializer instanceof Closure
            ? ($this->transactionInitializer)()
            : $this->transactionInitializer;

        $initializer->initialize($connection, $panel);
    }

    public function id(): string
    {
        return $this->id;
    }

    public static function own(?string $connection = null, string $prefix = 'azg_', string $hostKeys = 'string'): self
    {
        return app(StorageRegistry::class)->own($connection, $prefix, $hostKeys);
    }

    /** @internal Consumed authority reads share one PDO for their complete fence. */
    public function readSession(Reads $reads, ?string $panel = null, ?TransactionReads $sharedTransactionReads = null): StorageReadSession
    {
        return new StorageReadSession($this, $reads, fn (string $kind, ?string $class): Model => $this->makeModel($kind, $class), $panel, $sharedTransactionReads);
    }

    /** Keep host transactions read-only with respect to authority even across nested savepoints. */
    public function reserveSharedRead(DatabaseTransactionRecord $record, SharedPanelRead $read): void
    {
        while ($record->parent !== null) {
            $record = $record->parent;
        }
        $this->sharedReadRoots ??= new WeakMap;
        $previous = $this->sharedReadRoots[$record] ?? null;

        if ($this->current !== null || ($previous !== null && ! $previous->sameHost($read))) {
            throw InvalidConfigurationException::failing('authority_transaction', 'A shared authority read must stay in the same host transaction and execution context.');
        }
        $this->sharedReadRoots[$record] = $read;
    }

    /** @internal Only the storage's currently registered capability can authorize tentative reads. */
    public function authorityTransaction(?string $panel = null): ?AuthorityTransaction
    {
        $this->authorityTransaction?->assertActive();

        if ($this->authorityTransaction !== null && $panel !== null && ! isset($this->locked[$panel])) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Panel state must be locked by the authority root before reading.');
        }

        return $this->authorityTransaction;
    }

    /** @internal Start a joint host/authority root, locking state before the host callback.
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    public function withinAuthorityTransaction(string $panel, Closure $work): mixed
    {
        $connection = $this->connection();
        $pdo = $connection->getRawPdo();

        if ($connection->transactionLevel() !== 0 || ($pdo instanceof PDO && $pdo->inTransaction())) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Joint authority work requires a new root transaction.');
        }

        // Resolve once. A dynamic resolver must not select another handle between admission and BEGIN.
        // Application callbacks can have side effects that cannot be replayed after a deadlock.
        return $this->mutateOn($connection, $panel, static fn (): mixed => $work($connection), 1);
    }

    /**
     * @internal The active mutation that holds the panel lock; a write outside one is refused.
     *
     * @throws UnsupportedDirectWriteException
     */
    public function mutation(string $panel): StorageMutation
    {
        PermissionGrammar::assertPanelId($panel);
        $current = $this->current;

        if ($current === null || ! $current->holds($panel)) {
            throw new UnsupportedDirectWriteException('Panel '.$panel.' is written only inside its active storage mutation.');
        }

        return $current;
    }

    public function connectionName(): string
    {
        return $this->connection()->getName() ?? throw InvalidConfigurationException::failing('storage', 'Storage requires a named connection.');
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function hostKeys(): string
    {
        return $this->hostKeys;
    }

    public function connection(): Connection
    {
        if ($this->pinnedConnection !== null) {
            return $this->pinnedConnection;
        }

        if ($this->connectionResolver !== null) {
            return ($this->connectionResolver)();
        }

        if ($this->staticConnection === null) {
            throw InvalidConfigurationException::failing('storage', 'Storage requires a connection or connection resolver.');
        }

        return $this->staticConnection;
    }

    public function table(string $base): Builder
    {
        return $this->tableOn($this->connection(), $base);
    }

    private function tableOn(Connection $connection, string $base): Builder
    {
        return $connection->table($this->prefix.$base)->useWritePdo();
    }

    public function model(string $kind, ?string $class = null): Model
    {
        $model = $this->makeModel($kind, $class);
        $this->assertSchema();

        return $model;
    }

    /**
     * Checks that the model class fits its kind and this storage, without reading the database.
     *
     * @internal
     *
     * @throws StorageMismatchException
     */
    public function assertModel(string $kind, ?string $class = null): void
    {
        $this->makeModel($kind, $class, bind: false);
    }

    private function makeModel(string $kind, ?string $class, bool $bind = true): Model
    {
        [$base, $table] = match ($kind) {
            'role_grant' => [RoleGrant::class, 'role_grants'],
            'permission_grant' => [PermissionGrant::class, 'permission_grants'],
            'permission' => [Permission::class, 'permissions'],
            default => throw new StorageMismatchException('Unknown storage model kind '.$kind.'.'),
        };
        $class ??= $this->defaultModels[$kind] ?? $base;
        $cacheKey = $kind.'|'.$class;
        $cached = $this->validatedModels[$cacheKey] ?? null;

        if ($cached !== null) {
            foreach ($cached['connections'] as $declaredConnection) {
                $this->assertConnectionSetting($class, $declaredConnection);
            }

            /** @var class-string<Model> $class */
            return $bind ? ModelBinding::bind(new $class, $this, $cached['table']) : new $class;
        }

        if (! is_a($class, $base, true)) {
            throw new StorageMismatchException('Storage model '.$class.' must extend '.$base.'.');
        }
        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable()) {
            throw new StorageMismatchException('Storage model '.$class.' must be concrete.');
        }
        $expectedTable = $this->prefix.$table;
        $defaults = $reflection->getDefaultProperties();
        $this->assertModelSetting($class, 'table', $defaults['table'] ?? null, $expectedTable);
        $declaredConnections = [];

        if (($defaults['connection'] ?? null) !== null) {
            $this->assertConnectionSetting($class, $defaults['connection']);
            $declaredConnections[] = $defaults['connection'];
        }

        do {
            $this->assertModelAttributes($class, $reflection, $expectedTable, $declaredConnections);
            foreach ($reflection->getTraits() as $trait) {
                $this->assertModelAttributes($class, $trait, $expectedTable, $declaredConnections);
            }
        } while (($reflection = $reflection->getParentClass()) !== false);

        $this->validatedModels[$cacheKey] = ['table' => $expectedTable, 'connections' => $declaredConnections];

        return $bind ? ModelBinding::bind(new $class, $this, $expectedTable) : new $class;
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     * @param  list<mixed>  $declaredConnections
     */
    private function assertModelAttributes(string $class, ReflectionClass $reflection, string $table, array &$declaredConnections): void
    {
        if (class_exists(Table::class)) {
            foreach ($reflection->getAttributes(Table::class) as $declaration) {
                $this->assertModelSetting($class, 'table', $declaration->newInstance()->name, $table);
            }
        }

        if (class_exists(ModelConnection::class)) {
            foreach ($reflection->getAttributes(ModelConnection::class) as $declaration) {
                $declared = $declaration->newInstance()->name;
                $this->assertConnectionSetting($class, $declared);
                $declaredConnections[] = $declared;
            }
        }
    }

    private function assertConnectionSetting(string $class, mixed $declared): void
    {
        if ($declared === null) {
            return;
        }

        $this->assertModelSetting($class, 'connection', $declared, $this->connectionName());
    }

    private function assertModelSetting(string $class, string $setting, mixed $declared, string $expected): void
    {
        if ($declared !== null && enum_value($declared) !== $expected) {
            throw new StorageMismatchException('Storage model '.$class.' declares '.$setting.' '.json_encode(enum_value($declared)).'; expected '.$expected.'.');
        }
    }

    public function state(string $panel): ?PanelState
    {
        PermissionGrammar::assertPanelId($panel);
        $connection = $this->connection();

        if ($this->transactionInitializer !== null && $connection->transactionLevel() === 0) {
            return $this->readSession(Reads::Primary, $panel)->state($panel);
        }

        $this->assertSchema($connection);
        $row = $this->tableOn($connection, 'panel_state')->where('panel', $panel)->first();

        return $row === null ? null : $this->panelState($row);
    }

    /**
     * @template T
     *
     * @param  string|list<string>  $panels
     * @param  Closure(StorageMutation): T  $work
     * @return T
     */
    public function mutate(string|array $panels, Closure $work, int $attempts = 3): mixed
    {
        return $this->mutateOn($this->connection(), $panels, $work, $attempts);
    }

    /**
     * @template T
     *
     * @param  string|list<string>  $panels
     * @param  Closure(StorageMutation): T  $work
     * @return T
     */
    private function mutateOn(Connection $connection, string|array $panels, Closure $work, int $attempts): mixed
    {
        $panels = is_string($panels) ? [$panels] : $panels;
        foreach ($panels as $panel) {
            PermissionGrammar::assertPanelId($panel);
        }
        $panels = array_values(array_unique($panels));
        sort($panels, SORT_STRING);

        if ($attempts < 1 || $panels === []) {
            throw new InvalidArgumentException('Mutation needs panels and at least one attempt.');
        }

        $nested = $connection->transactionLevel() > 0;

        if ($nested && $this->sharedReadRoots !== null) {
            foreach (app('db.transactions')->getPendingTransactions() as $record) {
                if ($record->connection === $connection->getName() && isset($this->sharedReadRoots[$record])) {
                    throw InvalidConfigurationException::failing('authority_transaction', 'A shared authority read cannot be upgraded to a grant mutation.');
                }
            }
        }

        if (! $nested && $this->transactionInitializer === null) {
            $this->assertSchema($connection);
        }
        $singlePanel = count($panels) === 1 ? $panels[0] : null;
        $previousPinned = $this->pinnedConnection;
        $this->pinnedConnection = $connection;

        try {
            for ($attempt = 1; ; $attempt++) {
                $committed = false;

                try {
                    return $connection->transaction(function () use ($connection, $panels, $singlePanel, $work, $nested, &$committed): mixed {
                        $connection->afterCommit(static function () use (&$committed): void {
                            $committed = true;
                        });

                        return $this->perform($connection, $panels, $singlePanel, $work, $nested);
                    }, 1);
                } catch (Throwable $error) {
                    if ($committed || $nested || $attempt >= $attempts || ! $this->causedByConcurrencyError($error)) {
                        throw $error;
                    }
                    usleep(random_int(5, 25) * $attempt * 1000);
                }
            }
        } finally {
            $this->pinnedConnection = $previousPinned;
        }
    }

    /** @template T
     * @param  list<string>  $panels
     * @param  Closure(StorageMutation): T  $work
     * @return T
     */
    private function perform(Connection $connection, array $panels, ?string $singlePanel, Closure $work, bool $nested): mixed
    {
        $parent = $this->current;
        $previousLocks = $this->locked;
        $previousTouches = $this->pendingTouches;
        $previousEpochs = $this->pendingEpochs;
        $previousSubjects = $this->pendingSubjects;
        $previousTransaction = $this->authorityTransaction;
        $mutation = null;

        try {
            if (! $nested) {
                $this->authorityTransaction = AuthorityTransaction::begin($this);
                $this->initializeTransactionContext($connection, $singlePanel);
            }
            $this->authorityTransaction?->assertActive();
            $this->assertSchema($connection);
            $states = [];
            foreach ($panels as $panel) {
                $states[$panel] = $this->locked[$panel] ??= $this->lockPanel($panel);
            }
            $mutation = new StorageMutation($this, $states, $nested);
            $this->current = $mutation;
            $result = $work($mutation);
            $this->authorityTransaction?->assertActive();
            foreach ($mutation->touched() as $panel) {
                $this->pendingTouches[$panel] = true;

                if ($mutation->touchesEpoch($panel)) {
                    $this->pendingEpochs[$panel] = true;
                }
                $this->pendingSubjects[$panel] = ($this->pendingSubjects[$panel] ?? []) + $mutation->touchedSubjects($panel);

                if ($parent !== null && $parent->holds($panel)) {
                    $parent->absorb($panel, $mutation->touchesEpoch($panel), $mutation->touchedSubjects($panel));
                }
            }

            if ($parent === null) {
                $touched = array_keys($this->pendingTouches);
                foreach ($touched as $panel) {
                    $this->commitTouch($panel);
                }
            }

            if ($parent === null && $touched !== []) {
                $connection->afterCommit(static fn () => event(new StorageTouched($touched)));
            }
            foreach ($mutation->callbacks() as $callback) {
                $connection->afterCommit($callback);
            }

            return $result;
        } catch (Throwable $error) {
            $this->locked = $previousLocks;
            $this->pendingTouches = $previousTouches;
            $this->pendingEpochs = $previousEpochs;
            $this->pendingSubjects = $previousSubjects;

            throw $error;
        } finally {
            if ($previousTransaction !== $this->authorityTransaction) {
                $this->authorityTransaction?->close();
                $this->authorityTransaction = $previousTransaction;
            }
            $mutation?->close();
            $this->current = $parent;

            if ($parent === null) {
                $this->locked = [];
                $this->pendingTouches = [];
                $this->pendingEpochs = [];
                $this->pendingSubjects = [];
            }
        }
    }

    /** @var array<string, true> */
    private array $pendingTouches = [];

    /** @var array<string, true> */
    private array $pendingEpochs = [];

    /** @var array<string, array<string, array{string, string}>> */
    private array $pendingSubjects = [];

    /**
     * The root commit of a touched panel, under its lock: the version always moves; the epoch moves for a change
     * whose subjects are not named; each named subject's revision moves (a missing revision row is revision 0, rows
     * are never deleted). Subjects are written in a canonical order.
     */
    private function commitTouch(string $panel): void
    {
        $this->table('panel_state')->where('panel', $panel)
            ->incrementEach(isset($this->pendingEpochs[$panel]) ? ['version' => 1, 'epoch' => 1] : ['version' => 1], ['updated_at' => gmdate('Y-m-d H:i:s')]);
        $subjects = $this->pendingSubjects[$panel] ?? [];
        ksort($subjects, SORT_STRING);
        foreach ($subjects as [$type, $id]) {
            $id = HostKeyColumns::bound($this->hostKeys, $id);
            $this->table('subject_revisions')->insertOrIgnore(['panel' => $panel, 'subject_type' => $type, 'subject_id' => $id, 'revision' => 0]);
            $this->table('subject_revisions')->where('panel', $panel)->where('subject_type', $type)->where('subject_id', $id)->increment('revision');
        }
    }

    /**
     * @internal A new incarnation of the panel state, the reset after a manual change or a restore of the database.
     *
     * Runs inside the root mutation that holds the lock of `panel_state` — the lock every write of the panel takes —
     * and marks the panel touched, so the root commit also raises its version. Tokens and cached decisions of the old
     * incarnation never pass the fence again. A rollback or retry of the root keeps the old incarnation.
     *
     * @throws UnsupportedDirectWriteException outside the active mutation of the panel
     * @throws InvalidConfigurationException inside a nested mutation: a reset is its own root
     */
    public function renewIncarnation(string $panel): PanelState
    {
        $mutation = $this->mutation($panel);

        if ($mutation->isNested()) {
            throw InvalidConfigurationException::failing('panel_state', 'A reset of panel '.$panel.' runs in its own root mutation, not inside another transaction.');
        }
        $state = $mutation->state($panel);
        $renewed = new PanelState($panel, $state->version, strtolower((string) Str::ulid()), $state->updatedAt, $state->epoch);
        $this->table('panel_state')->where('panel', $panel)->update(['incarnation' => $renewed->incarnation]);
        $this->locked[$panel] = $renewed;
        $mutation->renewed($renewed);
        $mutation->touch($panel);

        return $renewed;
    }

    /** @return array{version: int, identity_codec: int, storage_id: string, prefix: string, host_keys: string} */
    public function schema(): array
    {
        return ['version' => self::SCHEMA_VERSION, 'identity_codec' => IdentityCodec::VERSION,
            'storage_id' => $this->id, 'prefix' => $this->prefix, 'host_keys' => $this->hostKeys];
    }

    private function assertSchema(?Connection $connection = null): void
    {
        $connection ??= $this->connection();
        $fingerprint = $this->connectionFingerprint($connection);

        if ($fingerprint !== null && isset($this->checkedConnections[$fingerprint])) {
            return;
        }

        if ($this->transactionInitializer !== null && $connection->transactionLevel() === 0) {
            $this->readSession(Reads::Primary)->ensureSchema();
            $fingerprint ??= $this->connectionFingerprint($connection);

            if ($fingerprint !== null) {
                $this->markConnectionChecked($fingerprint);
            }

            return;
        }

        $this->verifySchema($connection);
        $fingerprint ??= $this->connectionFingerprint($connection);

        if ($fingerprint !== null) {
            $this->markConnectionChecked($fingerprint);
        }
    }

    private function connectionFingerprint(Connection $connection): ?string
    {
        $name = $connection->getName() ?? '';

        if ($name === '') {
            return null;
        }

        $config = $connection->getConfig();
        $filtered = is_array($config)
            ? array_intersect_key($config, array_flip(['driver', 'host', 'port', 'unix_socket', 'database', 'search_path', 'schema', 'prefix']))
            : [];
        ksort($filtered, SORT_STRING);

        $parts = [
            $name,
            $connection->getDriverName(),
            $connection->getDatabaseName(),
            $connection->getTablePrefix(),
            json_encode($filtered, JSON_THROW_ON_ERROR),
        ];

        if ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:') {
            $pdo = $connection->getRawPdo();

            if (! $pdo instanceof PDO) {
                return null;
            }

            $parts[] = (string) spl_object_id($pdo);
        }

        return IdentityCodec::digest($parts);
    }

    private function markConnectionChecked(string $fingerprint): void
    {
        if (isset($this->checkedConnections[$fingerprint])) {
            return;
        }

        if (count($this->checkedConnections) >= self::MAX_CHECKED_CONNECTIONS) {
            array_shift($this->checkedConnections);
        }

        $this->checkedConnections[$fingerprint] = true;
    }

    /**
     * Compares the stored `storage_state` with the configuration of this storage now, whatever an earlier check found.
     *
     * @internal read by the doctor
     *
     * @throws StorageMismatchException when the state differs or cannot be read; a read failure is the previous exception
     */
    public function verifySchema(?Connection $connection = null): void
    {
        $connection ??= $this->connection();
        $expected = $this->schema();

        try {
            $found = StoredSchema::decoded($this->tableOn($connection, 'storage_state')->where('id', 1)->first());
        } catch (QueryException|JsonException $error) {
            StoredSchema::unreadable($this->id, $expected, $error);
        }

        StoredSchema::matches($this->id, $expected, $found);
    }

    private function lockPanel(string $panel): PanelState
    {
        $query = $this->table('panel_state')->where('panel', $panel);
        $row = $this->connection()->getDriverName() === 'sqlite' ? null : $query->lockForUpdate()->first();

        if ($row === null) {
            $this->table('panel_state')->insertOrIgnore(['panel' => $panel, 'version' => 0,
                'incarnation' => strtolower((string) Str::ulid()), 'updated_at' => gmdate('Y-m-d H:i:s')]);
            $row = $query->lockForUpdate()->firstOrFail();
        }

        return $this->panelState($row);
    }

    private function panelState(stdClass $row): PanelState
    {
        return PanelState::fromRow($row);
    }
}
