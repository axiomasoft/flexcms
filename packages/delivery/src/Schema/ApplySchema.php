<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Schema\Exceptions\SchemaDriftException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaLockTimeoutException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use stdClass;

/**
 * Applies a validated SchemaPlan on one physical PostgreSQL connection under a single host advisory
 * transaction lock and outer transaction covering DDL, module ownership claims, and Laravel's migrations journal.
 */
final readonly class ApplySchema
{
    public function __construct(
        private DatabaseManager $db,
        private SchemaMigrator $migrator,
        private CompareSchema $compare,
        private ?SchemaExecutionHooks $hooks = null,
    ) {}

    /**
     * @throws SchemaPlanException
     * @throws SchemaDriftException
     * @throws SchemaSplitConnectionException
     * @throws SchemaLockTimeoutException
     */
    public function handle(SchemaPlan $plan): SchemaReport
    {
        if ($plan->compatibilityIssues !== []) {
            throw new SchemaPlanException(
                'incompatible_schema_change',
                'Cannot apply SchemaPlan containing unresolved compatibility issues.',
                ['issues' => $plan->compatibilityIssues],
            );
        }

        $db = $this->db->connection($plan->connection);
        $this->assertTargetDatabase($db, $plan->database, $plan->connection);

        $appliedAll = [];
        $alreadyAppliedAll = [];
        $groupTraces = [];
        $sqlLog = [];

        $lockKey = $this->advisoryLockKey($plan->connection, $plan->database);

        foreach ($plan->groups as $group) {
            $groupKey = $group['scope'].':'.$group['lifecycle'];
            $groupSetLookup = array_fill_keys($group['setIds'], true);
            $groupMigrations = array_values(array_filter(
                $plan->migrations,
                static fn (array $m): bool => isset($groupSetLookup[$m['setId']]),
            ));

            // Start timing counter BEFORE entering the measured lock-wait section.
            $lockWaitStartNs = hrtime(true);
            $trace = [];
            $groupApplied = [];
            $groupAlready = [];

            try {
                $db->transaction(function () use (
                    $db,
                    $plan,
                    $group,
                    $groupKey,
                    $groupMigrations,
                    $lockKey,
                    $lockWaitStartNs,
                    &$trace,
                    &$groupApplied,
                    &$groupAlready,
                    &$sqlLog,
                ): void {
                    $lockMs = max(1, $plan->lockTimeoutMs);
                    $stmtMs = max(1, $plan->statementTimeoutMs);
                    $db->statement("SET LOCAL lock_timeout = '{$lockMs}ms'");
                    $db->statement("SET LOCAL statement_timeout = '{$stmtMs}ms'");

                    // Lock order: Host advisory xact lock -> Packman boundary lock -> DDL
                    $db->selectOne(
                        'SELECT pg_advisory_xact_lock(?, ?)',
                        [$plan->advisoryLockNamespace, $lockKey],
                        false,
                    );
                    $lockAcquiredNs = hrtime(true);
                    $lockWaitMs = ($lockAcquiredNs - $lockWaitStartNs) / 1_000_000.0;

                    $beforeSession = $this->readTransactionIdentity($db);
                    if ($beforeSession['database'] !== $plan->database) {
                        throw new SchemaSplitConnectionException(
                            'foreign_database',
                            "Connection '{$plan->connection}' resolved to database '{$beforeSession['database']}', expected '{$plan->database}'.",
                            ['actual' => $beforeSession['database'], 'expected' => $plan->database],
                        );
                    }

                    if ($this->hooks?->afterLockAcquired !== null) {
                        ($this->hooks->afterLockAcquired)($db, $groupKey, $beforeSession['pid'], $beforeSession['xactId']);
                    }

                    // Re-verify migration file SHA-256 digests under lock before any DDL.
                    foreach ($groupMigrations as $m) {
                        $currentHash = is_file($m['path']) ? hash_file('sha256', $m['path']) : false;
                        if ($currentHash === false || ! hash_equals($m['sha256'], $currentHash)) {
                            throw new SchemaPlanException(
                                'migration_hash_mismatch',
                                "Migration '{$m['migration']}' changed on disk while acquiring lock.",
                                ['migration' => $m['migration'], 'expected' => $m['sha256'], 'actual' => $currentHash],
                            );
                        }
                    }

                    // Inspect current state under lock before deciding whether to run DDL.
                    $preDiff = $this->compare->handle($plan);
                    if ($preDiff->journalDuplicates !== []) {
                        throw new SchemaDriftException(
                            'duplicate_journal_entry',
                            'Duplicate entries detected in migrations journal: '.implode(', ', $preDiff->journalDuplicates),
                            ['duplicates' => $preDiff->journalDuplicates],
                        );
                    }
                    if ($preDiff->journalUnknown !== []) {
                        throw new SchemaDriftException(
                            'unknown_journal_entry',
                            'Unknown entries detected in migrations journal: '.implode(', ', $preDiff->journalUnknown),
                            ['unknown' => $preDiff->journalUnknown],
                        );
                    }
                    if (in_array($preDiff->state, [
                        SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA,
                        SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL,
                        SchemaDiff::STATE_STRUCTURE_MISMATCH,
                    ], true)) {
                        throw new SchemaDriftException(
                            $preDiff->state,
                            "Pre-apply schema drift detected ({$preDiff->state}) on '{$plan->database}'.",
                            ['state' => $preDiff->state, 'firstDifference' => $preDiff->firstDifference],
                        );
                    }

                    $alreadySet = array_fill_keys($preDiff->journalApplied, true);
                    $pendingNames = [];
                    foreach ($groupMigrations as $m) {
                        if (isset($alreadySet[$m['migration']])) {
                            $groupAlready[] = $m['migration'];
                        } else {
                            $pendingNames[] = $m['migration'];
                        }
                    }

                    $ddlCount = 0;
                    $ddlPid = $beforeSession['pid'];
                    $ddlXactId = $beforeSession['xactId'];
                    $journalPid = $beforeSession['pid'];
                    $journalXactId = $beforeSession['xactId'];

                    if ($pendingNames !== []) {
                        $events = $db->getEventDispatcher();
                        $inMigration = false;
                        $currentMigrationName = '';
                        $listenerError = null;

                        $queryListener = function (QueryExecuted $event) use (
                            $db,
                            &$ddlCount,
                            &$ddlPid,
                            &$ddlXactId,
                            &$journalPid,
                            &$journalXactId,
                            &$sqlLog,
                            &$inMigration,
                        ): void {
                            $sql = trim($event->sql);
                            $lower = strtolower($sql);
                            // Ignore our own identity probes
                            if (str_contains($lower, 'pg_current_xact_id')) {
                                return;
                            }

                            $isDdl = str_starts_with($lower, 'create ')
                                || str_starts_with($lower, 'alter ')
                                || str_starts_with($lower, 'drop ');
                            $isJournalInsert = str_starts_with($lower, 'insert into "migrations"')
                                || str_starts_with($lower, 'insert into migrations');

                            if ($event->connectionName !== $db->getName()) {
                                if ($inMigration && $isDdl) {
                                    ++$ddlCount;
                                    $sqlLog[] = '[foreign-connection:'.$event->connectionName.'] '.$this->sanitizeSql($sql);
                                    $foreignId = $this->readTransactionIdentity($event->connection);
                                    $ddlPid = $foreignId['pid'];
                                    $ddlXactId = $foreignId['xactId'];
                                }

                                return;
                            }

                            if ($isDdl) {
                                ++$ddlCount;
                                $sqlLog[] = $this->sanitizeSql($sql);
                                $id = $this->readTransactionIdentity($db);
                                $ddlPid = $id['pid'];
                                $ddlXactId = $id['xactId'];
                            } elseif ($isJournalInsert) {
                                $sqlLog[] = $this->sanitizeSql($sql);
                                $id = $this->readTransactionIdentity($db);
                                $journalPid = $id['pid'];
                                $journalXactId = $id['xactId'];
                            }
                        };

                        $startedListener = static function (MigrationStarted $event) use (&$inMigration, &$currentMigrationName): void {
                            if ($event->method === 'up') {
                                $inMigration = true;
                                $currentMigrationName = (string) ($event->name ?? '');
                            }
                        };

                        $endedListener = function (MigrationEnded $event) use ($db, $groupKey, &$inMigration, &$currentMigrationName): void {
                            if ($event->method === 'up') {
                                $inMigration = false;
                                if ($this->hooks?->afterDdlBeforeJournal !== null) {
                                    ($this->hooks->afterDdlBeforeJournal)($db, $groupKey, $currentMigrationName);
                                }
                            }
                        };

                        $this->attachListeners($events, $queryListener, $startedListener, $endedListener);
                        try {
                            $scope = SchemaScope::from($group['scope']);
                            $connArg = $scope === SchemaScope::Dedicated ? null : $plan->connection;
                            $ran = $this->migrator->migrateSets($group['setIds'], $connArg);
                            $groupApplied = $ran;
                        } finally {
                            $this->detachListeners($events, $queryListener, $startedListener, $endedListener);
                        }

                        // Verify single PID and single PostgreSQL transaction across before, DDL, and journal write (N02).
                        if (
                            $ddlPid !== $beforeSession['pid']
                            || $journalPid !== $beforeSession['pid']
                            || $ddlXactId !== $beforeSession['xactId']
                            || $journalXactId !== $beforeSession['xactId']
                        ) {
                            throw new SchemaSplitConnectionException(
                                'split_connection',
                                'DDL and migrations journal did not execute on the same PostgreSQL backend PID and transaction.',
                                [
                                    'before' => $beforeSession,
                                    'ddlPid' => $ddlPid,
                                    'ddlXactId' => $ddlXactId,
                                    'journalPid' => $journalPid,
                                    'journalXactId' => $journalXactId,
                                ],
                            );
                        }

                        // Verify delta matches expected pending migrations for this group.
                        $expectedSorted = $pendingNames;
                        sort($expectedSorted, SORT_STRING);
                        $actualSorted = $groupApplied;
                        sort($actualSorted, SORT_STRING);
                        if ($actualSorted !== $expectedSorted) {
                            throw new SchemaDriftException(
                                'applied_delta_mismatch',
                                'Applied migration delta does not match planned pending migrations for group '.$groupKey,
                                ['expected' => $expectedSorted, 'actual' => $actualSorted],
                            );
                        }

                        // For Module groups, verify mod_records ownership claims exist for each owner!
                        if ($group['lifecycle'] === SchemaLifecycle::Module->value) {
                            $this->assertModuleClaimsRecorded($db, $groupMigrations);
                        }

                        if ($this->hooks?->beforeCommit !== null) {
                            ($this->hooks->beforeCommit)($db, $groupKey);
                        }
                    }

                    $lockHoldEndNs = hrtime(true);
                    $lockHoldMs = ($lockHoldEndNs - $lockAcquiredNs) / 1_000_000.0;

                    $trace = [
                        'group' => $groupKey,
                        'scope' => $group['scope'],
                        'lifecycle' => $group['lifecycle'],
                        'setIds' => $group['setIds'],
                        'database' => $beforeSession['database'],
                        'schema' => $beforeSession['schema'],
                        'owner' => $beforeSession['role'],
                        'pidBefore' => $beforeSession['pid'],
                        'pidDdl' => $ddlPid,
                        'pidJournal' => $journalPid,
                        'xactBefore' => $beforeSession['xactId'],
                        'xactDdl' => $ddlXactId,
                        'xactJournal' => $journalXactId,
                        'ddlCount' => $ddlCount,
                        'appliedCount' => count($groupApplied),
                        'alreadyAppliedCount' => count($groupAlready),
                        'lockWaitMs' => round($lockWaitMs, 3),
                        'lockHoldMs' => round($lockHoldMs, 3),
                    ];
                });
            } catch (QueryException $e) {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                if ($sqlState === '55P03') {
                    throw new SchemaLockTimeoutException(
                        'lock_timeout',
                        "PostgreSQL lock timeout ({$plan->lockTimeoutMs}ms) exceeded while acquiring schema lock on '{$plan->database}'.",
                        ['connection' => $plan->connection, 'database' => $plan->database, 'sqlState' => $sqlState],
                        $e,
                    );
                }
                throw $e;
            }

            if ($this->hooks?->afterCommitBeforeReturn !== null) {
                ($this->hooks->afterCommitBeforeReturn)($groupKey);
            }

            array_push($appliedAll, ...$groupApplied);
            array_push($alreadyAppliedAll, ...$groupAlready);
            $groupTraces[] = $trace;
        }

        // Independent post-commit catalog & journal verification.
        $postDiff = $this->compare->handle($plan);
        if (! $postDiff->matches) {
            throw new SchemaDriftException(
                $postDiff->state,
                "Post-commit schema verification failed ({$postDiff->state}) on '{$plan->database}'.",
                ['diff' => $postDiff->toArray()],
            );
        }

        return new SchemaReport(
            releaseId: $plan->releaseId,
            profile: $plan->profile,
            connection: $plan->connection,
            database: $plan->database,
            planDigest: $plan->planDigest,
            applied: $appliedAll,
            alreadyApplied: $alreadyAppliedAll,
            groupTraces: $groupTraces,
            sqlLog: $sqlLog,
            diff: $postDiff,
        );
    }

    private function assertTargetDatabase(Connection $db, string $expectedDatabase, string $connectionName): void
    {
        $row = $db->selectOne('SELECT current_database() AS db', [], false);
        $actual = is_object($row) && isset($row->db) && is_string($row->db) ? $row->db : '';
        if ($actual !== $expectedDatabase) {
            throw new SchemaSplitConnectionException(
                'foreign_database',
                "Refusing to apply plan for '{$expectedDatabase}' on connection '{$connectionName}' connected to '{$actual}'.",
                ['connection' => $connectionName, 'expected' => $expectedDatabase, 'actual' => $actual],
            );
        }
    }

    /** @return array{database: string, schema: string, role: string, pid: int, xactId: string} */
    private function readTransactionIdentity(Connection $db): array
    {
        $row = $db->selectOne(
            'SELECT current_database() AS db, current_schema() AS schema_name, current_user AS role_name, pg_backend_pid() AS pid, pg_current_xact_id()::text AS xid',
            [],
            false,
        );
        assert($row instanceof stdClass);

        return [
            'database' => (string) $row->db,
            'schema' => (string) $row->schema_name,
            'role' => (string) $row->role_name,
            'pid' => (int) $row->pid,
            'xactId' => (string) $row->xid,
        ];
    }

    private function advisoryLockKey(string $connection, string $database): int
    {
        $hash = crc32("flexcms:schema:{$connection}:{$database}");
        // Convert unsigned 32-bit CRC into signed 32-bit int for PG int4 pg_advisory_xact_lock(int4, int4)
        if ($hash > 2_147_483_647) {
            $hash -= 4_294_967_296;
        }

        return $hash;
    }

    private function sanitizeSql(string $sql): string
    {
        // Collapse whitespace only; Laravel QueryExecuted::sql uses '?' placeholders without bound values.
        return preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);
    }

    /** @param list<array<string, mixed>> $groupMigrations */
    private function assertModuleClaimsRecorded(Connection $db, array $groupMigrations): void
    {
        $owners = array_values(array_unique(array_map(static fn (array $m): string => (string) $m['owner'], $groupMigrations)));
        foreach ($owners as $owner) {
            $count = (int) $db->table('mod_records')->where('module_name', $owner)->count();
            if ($count < 1) {
                throw new SchemaDriftException(
                    'owner_mismatch',
                    "Module '{$owner}' migrations completed without any ownership claims recorded in mod_records.",
                    ['owner' => $owner],
                );
            }
        }
    }

    private function attachListeners(
        mixed $events,
        callable $queryListener,
        callable $startedListener,
        callable $endedListener,
    ): void {
        if (! $events instanceof Dispatcher) {
            return;
        }
        $events->listen(QueryExecuted::class, $queryListener);
        $events->listen(MigrationStarted::class, $startedListener);
        $events->listen(MigrationEnded::class, $endedListener);
    }

    private function detachListeners(
        mixed $events,
        callable $queryListener,
        callable $startedListener,
        callable $endedListener,
    ): void {
        if (! $events instanceof Dispatcher) {
            return;
        }
        foreach ([
            QueryExecuted::class => $queryListener,
            MigrationStarted::class => $startedListener,
            MigrationEnded::class => $endedListener,
        ] as $eventName => $owned) {
            $raw = $events->getRawListeners()[$eventName] ?? [];
            $events->forget($eventName);
            foreach ($raw as $listener) {
                if ($listener !== $owned) {
                    $events->listen($eventName, $listener);
                }
            }
        }
    }
}
