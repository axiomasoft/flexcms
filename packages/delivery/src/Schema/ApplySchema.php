<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Schema\Exceptions\SchemaDriftException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaLockTimeoutException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use stdClass;
use WeakMap;

/**
 * Applies a validated SchemaPlan on one physical PostgreSQL database under an outer session-level
 * advisory lock (alias-independent, held through post-commit verification) and per-group transactions
 * covering DDL, module ownership claims, and Laravel's migrations journal.
 */
final class ApplySchema
{
    /**
     * Tracks a single reusable beforeExecuting guard slot per Connection instance to avoid closure buildup.
     *
     * @var ?WeakMap<Connection, stdClass>
     */
    private static ?WeakMap $connectionGuards = null;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly SchemaMigrator $migrator,
        private readonly CompareSchema $compare,
        private readonly ?SchemaExecutionHooks $hooks = null,
    ) {}

    /**
     * Computes an alias-independent 32-bit PostgreSQL advisory lock key for one physical database + schema.
     */
    public static function advisoryLockKey(string $database, string $schema = 'public'): int
    {
        $hash = crc32("flexcms:schema:{$database}:{$schema}");
        if ($hash > 2_147_483_647) {
            $hash -= 4_294_967_296;
        }

        return $hash;
    }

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

        // Require verified expectedCatalog and all inter-group intermediate baselines BEFORE acquiring lock or opening any transaction (T02-R1-01).
        $this->assertBaselinesPresent($plan);

        $this->compare->assertTargetIdentity($plan);
        $db = $this->db->connection($plan->connection);

        $appliedAll = [];
        $alreadyAppliedAll = [];
        $groupTraces = [];
        $sqlLog = [];

        $lockKey = self::advisoryLockKey($plan->database, $plan->schemaName);
        $lockMs = max(1, $plan->lockTimeoutMs);
        $stmtMs = max(1, $plan->statementTimeoutMs);

        // Acquire outer session-level advisory lock spanning ALL groups and post-commit verification (T02-R1-05).
        $outerLockAcquired = false;
        $lockOwnerPid = null;
        $outerLockWaitMs = 0.0;
        $outerLockAcquiredNs = 0;

        $db->statement("SET lock_timeout = '{$lockMs}ms'");
        $outerLockWaitStartNs = hrtime(true);
        try {
            $lockRow = $db->selectOne(
                'SELECT pg_advisory_lock(?, ?), pg_backend_pid() AS pid',
                [$plan->advisoryLockNamespace, $lockKey],
                false,
            );
            $outerLockAcquired = true;
            $lockOwnerPid = is_object($lockRow) && isset($lockRow->pid) ? (int) $lockRow->pid : null;
            $outerLockAcquiredNs = hrtime(true);
            $outerLockWaitMs = ($outerLockAcquiredNs - $outerLockWaitStartNs) / 1_000_000.0;
        } catch (QueryException $e) {
            $this->resetSessionLockTimeout($db);
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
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

        $completedNormally = false;
        try {
            $this->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, 'post_acquire');
            $this->compare->assertTargetIdentity($plan);

            foreach ($plan->groups as $groupIndex => $group) {
                $groupKey = $group['scope'].':'.$group['lifecycle'];
                $this->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, "before_group:{$groupKey}");
                $groupSetLookup = array_fill_keys($group['setIds'], true);
                $groupMigrations = array_values(array_filter(
                    $plan->migrations,
                    static fn (array $m): bool => isset($groupSetLookup[$m['setId']]),
                ));

                $groupStartNs = hrtime(true);
                $trace = [];
                $groupApplied = [];
                $groupAlready = [];

                try {
                    $db->transaction(function () use (
                        $db,
                        $plan,
                        $group,
                        $groupIndex,
                        $groupKey,
                        $groupMigrations,
                        $lockKey,
                        $lockOwnerPid,
                        $lockMs,
                        $stmtMs,
                        $outerLockWaitMs,
                        $groupStartNs,
                        &$trace,
                        &$groupApplied,
                        &$groupAlready,
                        &$sqlLog,
                    ): void {
                        $db->statement("SET LOCAL lock_timeout = '{$lockMs}ms'");
                        $db->statement("SET LOCAL statement_timeout = '{$stmtMs}ms'");

                        $beforeSession = $this->readTransactionIdentity($db);
                        if ($lockOwnerPid !== null && $beforeSession['pid'] !== $lockOwnerPid) {
                            throw new SchemaLockTimeoutException(
                                'lock_session_lost',
                                "PostgreSQL backend session changed during transaction start on '{$plan->database}' (lock owner PID {$lockOwnerPid}, current PID {$beforeSession['pid']}).",
                                ['expectedPid' => $lockOwnerPid, 'actualPid' => $beforeSession['pid'], 'group' => $groupKey],
                            );
                        }
                        $this->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, "in_tx:{$groupKey}");
                        if ($beforeSession['database'] !== $plan->database) {
                            throw new SchemaSplitConnectionException(
                                'foreign_database',
                                "Connection '{$plan->connection}' resolved to database '{$beforeSession['database']}', expected '{$plan->database}'.",
                                ['actual' => $beforeSession['database'], 'expected' => $plan->database],
                            );
                        }
                        if ($beforeSession['schema'] !== $plan->schemaName) {
                            throw new SchemaSplitConnectionException(
                                'foreign_schema',
                                "Connection '{$plan->connection}' resolved to schema '{$beforeSession['schema']}', expected '{$plan->schemaName}'.",
                                ['actual' => $beforeSession['schema'], 'expected' => $plan->schemaName],
                            );
                        }

                        if ($this->hooks?->afterLockAcquired !== null) {
                            ($this->hooks->afterLockAcquired)($db, $groupKey, $beforeSession['pid'], $beforeSession['xactId']);
                        }

                        // Two-way re-verification of set directories and file SHA-256 digests under lock before any DDL (T02-R1-04).
                        $this->verifyGroupFilesUnderLock($plan, $group['setIds'], $groupMigrations);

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
                            SchemaDiff::STATE_BASELINE_MISSING,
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
                        $claimsCount = 0;
                        $journalCount = 0;
                        $ddlPid = null;
                        $ddlXactId = null;
                        $claimsPid = null;
                        $claimsXactId = null;
                        $journalPid = null;
                        $journalXactId = null;
                        /** @var ?array<string, mixed> $firstSplitMismatch */
                        $firstSplitMismatch = null;

                        if ($pendingNames !== []) {
                            $events = $db->getEventDispatcher();
                            $inMigration = false;
                            $currentMigrationName = '';

                            $guardState = new stdClass();
                            $guardState->active = true;
                            $guardState->allowedConnection = $db;
                            $guardState->expectedDatabase = $plan->database;
                            $guardState->expectedSchema = $plan->schemaName;

                            // Pre-SQL guard on every already-open connection via Connection::beforeExecuting() (runs BEFORE PDO execute!).
                            $guardedConns = $this->armBeforeExecutingGuards($guardState, $firstSplitMismatch);

                            // Pre-SQL split-connection guard: arms beforeExecuting on newly established foreign connections
                            // and purges the cached handle BEFORE throwing, blocking retries inside the same migration (T02-R1-02).
                            $connectionListener = function (ConnectionEstablished $event) use ($guardState, &$firstSplitMismatch, &$guardedConns): void {
                                if ($guardState->active && $event->connection !== $guardState->allowedConnection) {
                                    if ($event->connection instanceof Connection) {
                                        $this->armSingleConnectionGuard($event->connection, $guardState, $firstSplitMismatch);
                                        $guardedConns[] = $event->connection;
                                    }
                                    if (is_string($event->connectionName) && $event->connectionName !== '' && $event->connectionName !== $guardState->allowedConnection->getName()) {
                                        $this->db->purge($event->connectionName);
                                    }
                                    $firstSplitMismatch ??= [
                                        'stage' => 'connection_established',
                                        'connection' => $event->connectionName,
                                    ];
                                    throw new SchemaSplitConnectionException(
                                        'split_connection',
                                        "Migration attempted to establish foreign database connection '{$event->connectionName}' during governed apply.",
                                        ['foreignConnection' => $event->connectionName, 'allowedConnection' => $guardState->allowedConnection->getName()],
                                    );
                                }
                            };

                            $queryListener = function (QueryExecuted $event) use (
                                $db,
                                $plan,
                                $beforeSession,
                                &$ddlCount,
                                &$claimsCount,
                                &$journalCount,
                                &$ddlPid,
                                &$ddlXactId,
                                &$claimsPid,
                                &$claimsXactId,
                                &$journalPid,
                                &$journalXactId,
                                &$firstSplitMismatch,
                                &$sqlLog,
                            ): void {
                                $sql = trim($event->sql);
                                $lower = strtolower($sql);
                                // Ignore our own identity probes
                                if (str_contains($lower, 'pg_current_xact_id')) {
                                    return;
                                }

                                $isDdl = str_starts_with($lower, 'create ')
                                    || str_starts_with($lower, 'alter ')
                                    || str_starts_with($lower, 'drop ')
                                    || str_contains($lower, 'create table ')
                                    || str_contains($lower, 'alter table ');
                                $isJournalInsert = $this->isTargetTableWrite($lower, 'migrations', ['insert']);
                                $isClaimWrite = $this->isTargetTableWrite($lower, 'mod_records', ['insert', 'update']);

                                if ($event->connection !== $db) {
                                    $foreignId = $this->readTransactionIdentity($event->connection);
                                    $firstSplitMismatch ??= [
                                        'stage' => 'query_executed_foreign',
                                        'connection' => $event->connectionName,
                                        'pid' => $foreignId['pid'],
                                        'xactId' => $foreignId['xactId'],
                                        'sql' => $this->sanitizeSql($sql),
                                    ];
                                    if ($isDdl) {
                                        ++$ddlCount;
                                        $ddlPid = $foreignId['pid'];
                                        $ddlXactId = $foreignId['xactId'];
                                        $sqlLog[] = '[foreign-connection:'.$event->connectionName.'] '.$this->sanitizeSql($sql);
                                    }

                                    return;
                                }

                                if ($isDdl || $isClaimWrite || $isJournalInsert) {
                                    $id = $this->readTransactionIdentity($db);
                                    $mismatch = $id['pid'] !== $beforeSession['pid']
                                        || $id['xactId'] !== $beforeSession['xactId']
                                        || $id['database'] !== $plan->database
                                        || $id['schema'] !== $plan->schemaName;

                                    if ($mismatch) {
                                        $firstSplitMismatch ??= [
                                            'stage' => $isDdl ? 'ddl' : ($isClaimWrite ? 'claims' : 'journal'),
                                            'expectedPid' => $beforeSession['pid'],
                                            'actualPid' => $id['pid'],
                                            'expectedXactId' => $beforeSession['xactId'],
                                            'actualXactId' => $id['xactId'],
                                            'expectedDatabase' => $plan->database,
                                            'actualDatabase' => $id['database'],
                                            'expectedSchema' => $plan->schemaName,
                                            'actualSchema' => $id['schema'],
                                        ];
                                    }

                                    if ($isDdl) {
                                        ++$ddlCount;
                                        $sqlLog[] = $this->sanitizeSql($sql);
                                        if ($mismatch || $ddlPid === null) {
                                            $ddlPid = $id['pid'];
                                            $ddlXactId = $id['xactId'];
                                        }
                                    } elseif ($isClaimWrite) {
                                        ++$claimsCount;
                                        if ($mismatch || $claimsPid === null) {
                                            $claimsPid = $id['pid'];
                                            $claimsXactId = $id['xactId'];
                                        }
                                    } elseif ($isJournalInsert) {
                                        ++$journalCount;
                                        $sqlLog[] = $this->sanitizeSql($sql);
                                        if ($mismatch || $journalPid === null) {
                                            $journalPid = $id['pid'];
                                            $journalXactId = $id['xactId'];
                                        }
                                    }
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

                            $this->attachListeners($events, $connectionListener, $queryListener, $startedListener, $endedListener);
                            try {
                                $scope = SchemaScope::from($group['scope']);
                                $connArg = $scope === SchemaScope::Dedicated ? null : $plan->connection;
                                $ran = $this->migrator->migrateSets($group['setIds'], $connArg);
                                $groupApplied = $ran;
                            } finally {
                                $guardState->active = false;
                                $this->disarmBeforeExecutingGuards($guardedConns);
                                $this->detachListeners($events, $connectionListener, $queryListener, $startedListener, $endedListener);
                            }

                            // Verify non-overwritable first split mismatch and required DDL/claims/journal observations (T02-R1-02 / N02).
                            if ($firstSplitMismatch !== null) {
                                throw new SchemaSplitConnectionException(
                                    'split_connection',
                                    'DDL, claims, or migrations journal violated single PostgreSQL backend PID/transaction invariant.',
                                    [
                                        'before' => $beforeSession,
                                        'firstMismatch' => $firstSplitMismatch,
                                        'ddlPid' => $ddlPid,
                                        'ddlXactId' => $ddlXactId,
                                        'claimsPid' => $claimsPid,
                                        'claimsXactId' => $claimsXactId,
                                        'journalPid' => $journalPid,
                                        'journalXactId' => $journalXactId,
                                    ],
                                );
                            }

                            if (
                                $ddlCount < 1
                                || $ddlPid !== $beforeSession['pid']
                                || $ddlXactId !== $beforeSession['xactId']
                                || $journalCount < count($pendingNames)
                                || $journalPid !== $beforeSession['pid']
                                || $journalXactId !== $beforeSession['xactId']
                            ) {
                                throw new SchemaSplitConnectionException(
                                    'split_connection',
                                    'Missing or mismatched DDL/journal transaction observation on governed PostgreSQL connection.',
                                    [
                                        'before' => $beforeSession,
                                        'ddlCount' => $ddlCount,
                                        'ddlPid' => $ddlPid,
                                        'ddlXactId' => $ddlXactId,
                                        'journalCount' => $journalCount,
                                        'expectedJournalCount' => count($pendingNames),
                                        'journalPid' => $journalPid,
                                        'journalXactId' => $journalXactId,
                                    ],
                                );
                            }

                            if (
                                $group['lifecycle'] === SchemaLifecycle::Module->value
                                && ($claimsCount < 1 || $claimsPid !== $beforeSession['pid'] || $claimsXactId !== $beforeSession['xactId'])
                            ) {
                                throw new SchemaSplitConnectionException(
                                    'split_connection',
                                    'Module ownership claims (mod_records) were not observed on the same PostgreSQL backend PID and transaction.',
                                    [
                                        'before' => $beforeSession,
                                        'claimsCount' => $claimsCount,
                                        'claimsPid' => $claimsPid,
                                        'claimsXactId' => $claimsXactId,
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

                            // For Module groups, verify schema-qualified mod_records ownership claims exist for each owner!
                            if ($group['lifecycle'] === SchemaLifecycle::Module->value) {
                                $this->assertModuleClaimsRecorded($db, $plan->schemaName, $groupMigrations);
                            }

                            if ($this->hooks?->beforeCommit !== null) {
                                ($this->hooks->beforeCommit)($db, $groupKey);
                            }

                            // Pre-COMMIT catalog & journal verification inside the transaction (T02v2-R1-01):
                            // compare uncommitted physical objects + journal against approved intermediate or final baseline.
                            $preCommitDiff = $this->compare->handle($plan);
                            $expectedPreCommitState = $groupIndex === count($plan->groups) - 1
                                ? SchemaDiff::STATE_APPLIED_CLEAN
                                : SchemaDiff::STATE_PARTIAL_PREFIX;
                            $preCommitClean = $preCommitDiff->state === $expectedPreCommitState
                                && $preCommitDiff->missing === []
                                && $preCommitDiff->extra === []
                                && $preCommitDiff->changed === []
                                && $preCommitDiff->ownerMismatch === []
                                && $preCommitDiff->journalUnknown === []
                                && $preCommitDiff->journalDuplicates === []
                                && ($expectedPreCommitState !== SchemaDiff::STATE_APPLIED_CLEAN || $preCommitDiff->matches);
                            if (! $preCommitClean) {
                                throw new SchemaDriftException(
                                    $preCommitDiff->state,
                                    "Pre-commit schema verification failed ({$preCommitDiff->state}) after group '{$groupKey}' on '{$plan->database}'.",
                                    [
                                        'group' => $groupKey,
                                        'expectedState' => $expectedPreCommitState,
                                        'diff' => $preCommitDiff->toArray(),
                                    ],
                                );
                            }
                        } else {
                            // No pending migrations in this group: record session identity cleanly with 0 DDL.
                            $ddlPid = $beforeSession['pid'];
                            $ddlXactId = $beforeSession['xactId'];
                            $journalPid = $beforeSession['pid'];
                            $journalXactId = $beforeSession['xactId'];
                        }

                        $groupEndNs = hrtime(true);
                        $groupHoldMs = ($groupEndNs - $groupStartNs) / 1_000_000.0;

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
                            'pidClaims' => $claimsPid,
                            'pidJournal' => $journalPid,
                            'xactBefore' => $beforeSession['xactId'],
                            'xactDdl' => $ddlXactId,
                            'xactClaims' => $claimsXactId,
                            'xactJournal' => $journalXactId,
                            'ddlCount' => $ddlCount,
                            'claimsCount' => $claimsCount,
                            'journalCount' => $journalCount,
                            'appliedCount' => count($groupApplied),
                            'alreadyAppliedCount' => count($groupAlready),
                            'lockWaitMs' => $groupIndex === 0 ? round($outerLockWaitMs, 3) : 0.0,
                            'lockHoldMs' => round($groupHoldMs, 3),
                        ];
                    });
                } catch (QueryException $e) {
                    $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                    if ($sqlState === '55P03') {
                        throw new SchemaLockTimeoutException(
                            'lock_timeout',
                            "PostgreSQL lock timeout ({$plan->lockTimeoutMs}ms) exceeded while applying schema on '{$plan->database}'.",
                            ['connection' => $plan->connection, 'database' => $plan->database, 'sqlState' => $sqlState],
                            $e,
                        );
                    }
                    throw $e;
                }

                // Still holding outer session advisory lock across inter-group boundary!
                if ($this->hooks?->afterCommitBeforeReturn !== null) {
                    ($this->hooks->afterCommitBeforeReturn)($groupKey);
                }

                array_push($appliedAll, ...$groupApplied);
                array_push($alreadyAppliedAll, ...$groupAlready);
                $groupTraces[] = $trace;
            }

            // Independent post-commit catalog & journal verification STILL under outer session advisory lock (T02-R1-05 / T02v2-R1-01):
            // reads committed catalog and journal via a fresh cloned PostgreSQL connection (different backend PID).
            $this->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, 'post_commit');
            $postDiff = $this->compare->handle($plan, useFreshConnection: true);
            $postCommitPid = isset($postDiff->snapshot->session['pid']) ? (int) $postDiff->snapshot->session['pid'] : null;
            if ($lockOwnerPid !== null && ($postCommitPid === null || $postCommitPid === $lockOwnerPid)) {
                throw new SchemaSplitConnectionException(
                    'post_commit_same_session',
                    "Post-commit verification did not read from an independent PostgreSQL backend session (lock PID {$lockOwnerPid}, verify PID ".($postCommitPid ?? 'null').').',
                    ['lockOwnerPid' => $lockOwnerPid, 'postCommitPid' => $postCommitPid],
                );
            }
            if (! $postDiff->matches) {
                throw new SchemaDriftException(
                    $postDiff->state,
                    "Post-commit schema verification failed ({$postDiff->state}) on '{$plan->database}'.",
                    ['diff' => $postDiff->toArray()],
                );
            }

            // Record total outer lock hold duration on the first trace for concurrency telemetry.
            if ($groupTraces !== [] && $outerLockAcquiredNs > 0) {
                $totalLockHoldMs = (hrtime(true) - $outerLockAcquiredNs) / 1_000_000.0;
                $groupTraces[0]['outerLockHoldMs'] = round($totalLockHoldMs, 3);
            }

            $completedNormally = true;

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
        } finally {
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
    }

    /**
     * Verifies that the plan carries verified final and inter-group catalog baselines BEFORE any DDL runs (T02-R1-01).
     *
     * @throws SchemaDriftException
     */
    private function assertBaselinesPresent(SchemaPlan $plan): void
    {
        if ($plan->expectedCatalog === null) {
            throw new SchemaDriftException(
                SchemaDiff::STATE_BASELINE_MISSING,
                "Cannot apply SchemaPlan on '{$plan->database}' without a verified expectedCatalog baseline.",
                ['profile' => $plan->profile, 'connection' => $plan->connection, 'database' => $plan->database],
            );
        }

        $groupCount = count($plan->groups);
        if ($groupCount <= 1) {
            return;
        }

        $prevNames = $plan->previousCatalog !== null ? $plan->previousCatalog->appliedMigrationNames() : null;
        if ($prevNames !== null) {
            sort($prevNames, SORT_STRING);
        }

        $accumulated = [];
        for ($idx = 0; $idx < $groupCount - 1; ++$idx) {
            $group = $plan->groups[$idx];
            $groupKey = $group['scope'].':'.$group['lifecycle'];
            $groupSetLookup = array_fill_keys($group['setIds'], true);
            foreach ($plan->migrations as $m) {
                if (isset($groupSetLookup[$m['setId']])) {
                    $accumulated[] = (string) $m['migration'];
                }
            }
            $sortedPrefix = array_values(array_unique($accumulated));
            sort($sortedPrefix, SORT_STRING);
            $prefixKey = hash('sha256', json_encode($sortedPrefix, JSON_THROW_ON_ERROR));

            $hasIntermediate = isset($plan->intermediateCatalogs[$prefixKey]);
            $matchesPrevious = $prevNames !== null && $prevNames === $sortedPrefix;

            if (! $hasIntermediate && ! $matchesPrevious) {
                throw new SchemaDriftException(
                    SchemaDiff::STATE_BASELINE_MISSING,
                    "Cannot apply multi-group SchemaPlan on '{$plan->database}' without verified intermediate baseline after group '{$groupKey}'.",
                    ['group' => $groupKey, 'prefixKey' => $prefixKey, 'migrationCount' => count($sortedPrefix)],
                );
            }
        }
    }

    /**
     * Verifies the physical PostgreSQL backend session PID still matches the lock owner and still holds the advisory lock (T02-R1-05).
     *
     * @throws SchemaLockTimeoutException
     */
    private function assertLockSessionIntact(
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
        $actualPid = is_object($row) && isset($row->pid) ? (int) $row->pid : -1;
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

    /**
     * Performs two-way directory + SHA-256 verification under lock before passing directories to Packman (T02-R1-04).
     *
     * @param  list<string>  $groupSetIds
     * @param  list<array<string, mixed>>  $groupMigrations
     */
    private function verifyGroupFilesUnderLock(SchemaPlan $plan, array $groupSetIds, array $groupMigrations): void
    {
        /** @var array<string, array<string, array<string, mixed>>> $bySet */
        $bySet = [];
        foreach ($groupMigrations as $m) {
            $bySet[(string) $m['setId']][(string) $m['migration']] = $m;
        }

        foreach ($groupSetIds as $setId) {
            $expectedInSet = $bySet[$setId] ?? [];
            $dir = $plan->setDirectories[$setId] ?? null;
            if ($dir === null || ! is_dir($dir)) {
                throw new SchemaPlanException(
                    'untrusted_path',
                    "SchemaSet '{$setId}' directory '{$dir}' is unavailable under lock.",
                    ['setId' => $setId, 'directory' => $dir],
                );
            }

            $files = glob($dir.'/*.php');
            if ($files === false) {
                $files = [];
            }
            sort($files, SORT_STRING);

            $seenOnDisk = [];
            foreach ($files as $file) {
                if (is_link($file)) {
                    throw new SchemaPlanException(
                        'untrusted_path',
                        "Migration file '{$file}' in '{$setId}' became a symlink under lock.",
                        ['setId' => $setId, 'file' => $file],
                    );
                }
                $name = basename($file, '.php');
                $seenOnDisk[$name] = true;
                if (! isset($expectedInSet[$name])) {
                    throw new SchemaPlanException(
                        'unexpected_migration_file',
                        "Unexpected migration file '{$name}' appeared in '{$setId}' before lock execution.",
                        ['setId' => $setId, 'migration' => $name, 'file' => $file],
                    );
                }
                $expectedSha = (string) $expectedInSet[$name]['sha256'];
                $currentSha = hash_file('sha256', $file);
                if ($currentSha === false || ! hash_equals($expectedSha, $currentSha)) {
                    throw new SchemaPlanException(
                        'migration_hash_mismatch',
                        "Migration '{$name}' changed on disk while acquiring lock.",
                        ['migration' => $name, 'expected' => $expectedSha, 'actual' => $currentSha],
                    );
                }
            }

            foreach ($expectedInSet as $expectedName => $_m) {
                if (! isset($seenOnDisk[$expectedName])) {
                    throw new SchemaPlanException(
                        'missing_migration_file',
                        "Planned migration '{$expectedName}' disappeared from '{$setId}' while acquiring lock.",
                        ['setId' => $setId, 'migration' => $expectedName, 'directory' => $dir],
                    );
                }
            }
        }
    }

    /**
     * Arms pre-SQL beforeExecuting guards on all currently open connections in DatabaseManager.
     *
     * @param  ?array<string, mixed>  $firstSplitMismatch
     * @return list<Connection>
     */
    private function armBeforeExecutingGuards(stdClass $guardState, ?array &$firstSplitMismatch): array
    {
        if (self::$connectionGuards === null) {
            self::$connectionGuards = new WeakMap();
        }

        $armed = [];
        foreach ($this->db->getConnections() as $conn) {
            if (! $conn instanceof Connection) {
                continue;
            }
            $this->armSingleConnectionGuard($conn, $guardState, $firstSplitMismatch);
            $armed[] = $conn;
        }

        return $armed;
    }

    /** @param ?array<string, mixed> $firstSplitMismatch */
    private function armSingleConnectionGuard(Connection $conn, stdClass $guardState, ?array &$firstSplitMismatch): void
    {
        if (self::$connectionGuards === null) {
            self::$connectionGuards = new WeakMap();
        }
        if (! isset(self::$connectionGuards[$conn])) {
            $slot = new stdClass();
            $slot->state = null;
            $slot->onMismatch = null;
            self::$connectionGuards[$conn] = $slot;
            $conn->beforeExecuting(static function (string $query, array $bindings, Connection $connection) use ($slot): void {
                $st = $slot->state;
                if ($st === null || ! $st->active) {
                    return;
                }
                if ($connection !== $st->allowedConnection) {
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
                            'allowedConnection' => $st->allowedConnection->getName(),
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
    private function disarmBeforeExecutingGuards(array $connections): void
    {
        if (self::$connectionGuards === null) {
            return;
        }
        foreach ($connections as $conn) {
            if (isset(self::$connectionGuards[$conn])) {
                self::$connectionGuards[$conn]->state = null;
                self::$connectionGuards[$conn]->onMismatch = null;
            }
        }
    }

    /** @param list<string> $verbs */
    private function isTargetTableWrite(string $lowerSql, string $table, array $verbs): bool
    {
        foreach ($verbs as $verb) {
            $prefix = $verb === 'insert' ? 'insert into ' : 'update ';
            if (! str_starts_with($lowerSql, $prefix)) {
                continue;
            }
            $rest = ltrim(substr($lowerSql, strlen($prefix)));
            if (
                str_starts_with($rest, '"'.$table.'"')
                || str_starts_with($rest, $table.' ')
                || str_starts_with($rest, $table.'(')
                || str_contains(strtok($rest, ' (') ?: '', '."'.$table.'"')
                || str_contains(strtok($rest, ' (') ?: '', '.'.$table)
            ) {
                return true;
            }
        }

        return false;
    }

    private function resetSessionLockTimeout(Connection $db): void
    {
        try {
            $db->statement('RESET lock_timeout');
        } catch (QueryException) {
            // Connection may already be closed after a forced crash.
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

    private function sanitizeSql(string $sql): string
    {
        return preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);
    }

    /** @param list<array<string, mixed>> $groupMigrations */
    private function assertModuleClaimsRecorded(Connection $db, string $schema, array $groupMigrations): void
    {
        $quotedSchema = '"'.str_replace('"', '""', $schema).'"';
        $owners = array_values(array_unique(array_map(static fn (array $m): string => (string) $m['owner'], $groupMigrations)));
        foreach ($owners as $owner) {
            $row = $db->selectOne(
                "SELECT count(*) AS cnt FROM {$quotedSchema}.\"mod_records\" WHERE module_name = ?",
                [$owner],
                false,
            );
            $count = is_object($row) && isset($row->cnt) ? (int) $row->cnt : 0;
            if ($count < 1) {
                throw new SchemaDriftException(
                    'owner_mismatch',
                    "Module '{$owner}' migrations completed without any ownership claims recorded in {$schema}.mod_records.",
                    ['owner' => $owner, 'schema' => $schema],
                );
            }
        }
    }

    private function attachListeners(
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

    private function detachListeners(
        mixed $events,
        callable $connectionListener,
        callable $queryListener,
        callable $startedListener,
        callable $endedListener,
    ): void {
        if (! $events instanceof Dispatcher) {
            return;
        }
        foreach ([
            ConnectionEstablished::class => $connectionListener,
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
