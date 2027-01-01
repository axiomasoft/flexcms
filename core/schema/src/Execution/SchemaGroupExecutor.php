<?php

declare(strict_types=1);

namespace Flex\Schema\Execution;

use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaDiff;
use Flex\Schema\Data\SchemaExecutionHooks;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Enums\ModuleJournal;
use Flex\Schema\Exceptions\SchemaDriftException;
use Flex\Schema\Exceptions\SchemaLockTimeoutException;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use stdClass;

/**
 * Executes a single canonical (scope, lifecycle) schema group inside one PostgreSQL transaction,
 * enforcing baseline presence, under-lock file digest integrity, single-PID/tx invariants,
 * module ownership claims, and pre-commit catalog verification.
 */
final readonly class SchemaGroupExecutor
{
    public function __construct(
        private DatabaseManager $db,
        private SchemaMigrator $migrator,
        private CompareSchema $compare,
        private SchemaLockGuard $lockGuard,
        private ?SchemaExecutionHooks $hooks = null,
    ) {}

    /**
     * Partitions SchemaSet IDs into canonical scope buckets executed strictly one scope per migrateSets() call:
     * Dedicated('control') -> other Dedicated (sorted by connection) -> Central -> Tenant.
     *
     * @param  list<string>  $setIds
     * @return list<array{scope: SchemaScope, connection: ?string, setIds: list<string>}>
     */
    public function partitionByScope(SchemaSets $sets, array $setIds): array
    {
        /** @var list<string> $dedicatedControl */
        $dedicatedControl = [];
        /** @var array<string, list<string>> $otherDedicated */
        $otherDedicated = [];
        /** @var list<string> $central */
        $central = [];
        /** @var list<string> $tenant */
        $tenant = [];

        foreach (array_values(array_unique($setIds)) as $id) {
            $set = $sets->get($id);
            if ($set->scope === SchemaScope::Dedicated) {
                if ($set->connection === 'control') {
                    $dedicatedControl[] = $set->id();
                } else {
                    $connKey = $set->connection ?? '';
                    $otherDedicated[$connKey][] = $set->id();
                }
            } elseif ($set->scope === SchemaScope::Central) {
                $central[] = $set->id();
            } else {
                $tenant[] = $set->id();
            }
        }

        $buckets = [];
        if ($dedicatedControl !== []) {
            sort($dedicatedControl, SORT_STRING);
            $buckets[] = ['scope' => SchemaScope::Dedicated, 'connection' => 'control', 'setIds' => $dedicatedControl];
        }

        ksort($otherDedicated, SORT_STRING);
        foreach ($otherDedicated as $connKey => $ids) {
            sort($ids, SORT_STRING);
            $buckets[] = ['scope' => SchemaScope::Dedicated, 'connection' => $connKey !== '' ? $connKey : null, 'setIds' => $ids];
        }

        if ($central !== []) {
            sort($central, SORT_STRING);
            $buckets[] = ['scope' => SchemaScope::Central, 'connection' => null, 'setIds' => $central];
        }

        if ($tenant !== []) {
            sort($tenant, SORT_STRING);
            $buckets[] = ['scope' => SchemaScope::Tenant, 'connection' => null, 'setIds' => $tenant];
        }

        return $buckets;
    }

    /**
     * Executes SchemaSets strictly grouped by SchemaScope (Dedicated -> Central -> Tenant).
     * Never mixes different SchemaScope values inside one SchemaMigrator::migrateSets() call.
     *
     * @param  list<string>  $setIds
     * @param  array<string, string|null>  $scopeConnections  Optional map of SchemaScope value => connection name
     * @return list<string> Applied migration names in execution order
     */
    public function executeSetsByScope(
        SchemaSets $sets,
        array $setIds,
        ?string $defaultConnection = null,
        array $scopeConnections = [],
    ): array {
        $applied = [];
        foreach ($this->partitionByScope($sets, $setIds) as $bucket) {
            $connArg = $bucket['scope'] === SchemaScope::Dedicated
                ? null
                : ($scopeConnections[$bucket['scope']->value] ?? $defaultConnection);
            $ran = $this->migrator->migrateSets($bucket['setIds'], $connArg);
            array_push($applied, ...$ran);
        }

        return $applied;
    }

    /**
     * Verifies that the plan carries verified final and inter-group catalog baselines BEFORE any DDL runs.
     *
     * @throws SchemaDriftException
     */
    public function assertBaselinesPresent(SchemaPlan $plan): void
    {
        if (! $plan->expectedCatalog instanceof SchemaCatalogSnapshot) {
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

        $prevNames = $plan->previousCatalog instanceof SchemaCatalogSnapshot ? $plan->previousCatalog->appliedMigrationNames() : null;
        if ($prevNames !== null) {
            sort($prevNames, SORT_STRING);
        }

        $accumulated = [];
        for ($idx = 0; $idx < $groupCount - 1; $idx++) {
            $group = $plan->groups[$idx];
            $groupKey = $group['scope'].':'.$group['lifecycle'];
            $groupSetLookup = array_fill_keys($group['setIds'], true);
            foreach ($plan->migrations as $m) {
                if (isset($groupSetLookup[$m['setId']])) {
                    $accumulated[] = $m['migration'];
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
     * @param  array<string, mixed>  $group
     * @param  list<string>  $sqlLog
     * @return array{applied: list<string>, alreadyApplied: list<string>, trace: array<string, mixed>}
     */
    public function executeGroup(
        Connection $db,
        SchemaPlan $plan,
        array $group,
        int $groupIndex,
        int $lockKey,
        ?int $lockOwnerPid,
        int $lockMs,
        int $stmtMs,
        float $outerLockWaitMs,
        array &$sqlLog,
    ): array {
        $groupKey = $group['scope'].':'.$group['lifecycle'];
        $this->lockGuard->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, "before_group:{$groupKey}");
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
                $trace = $this->runGroupTransaction(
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
                    (int) $groupStartNs,
                    $groupApplied,
                    $groupAlready,
                    $sqlLog,
                );
            });
        } catch (QueryException $e) {
            $sqlState = is_scalar($e->errorInfo[0] ?? $e->getCode()) ? (string) ($e->errorInfo[0] ?? $e->getCode()) : '';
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

        if ($this->hooks?->afterCommitBeforeReturn instanceof \Closure) {
            ($this->hooks->afterCommitBeforeReturn)($groupKey);
        }

        return [
            'applied' => $groupApplied,
            'alreadyApplied' => $groupAlready,
            'trace' => $trace,
        ];
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  list<array<string, mixed>>  $groupMigrations
     * @param  list<string>  $groupApplied
     * @param  list<string>  $groupAlready
     * @param  list<string>  $sqlLog
     * @return array<string, mixed>
     */
    private function runGroupTransaction(
        Connection $db,
        SchemaPlan $plan,
        array $group,
        int $groupIndex,
        string $groupKey,
        array $groupMigrations,
        int $lockKey,
        ?int $lockOwnerPid,
        int $lockMs,
        int $stmtMs,
        float $outerLockWaitMs,
        int $groupStartNs,
        array &$groupApplied,
        array &$groupAlready,
        array &$sqlLog,
    ): array {
        $db->statement("SET LOCAL lock_timeout = '{$lockMs}ms'");
        $db->statement("SET LOCAL statement_timeout = '{$stmtMs}ms'");

        $beforeSession = $this->lockGuard->readTransactionIdentity($db);
        if ($lockOwnerPid !== null && $beforeSession['pid'] !== $lockOwnerPid) {
            throw new SchemaLockTimeoutException(
                'lock_session_lost',
                "PostgreSQL backend session changed during transaction start on '{$plan->database}' (lock owner PID {$lockOwnerPid}, current PID {$beforeSession['pid']}).",
                ['expectedPid' => $lockOwnerPid, 'actualPid' => $beforeSession['pid'], 'group' => $groupKey],
            );
        }
        $this->lockGuard->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, "in_tx:{$groupKey}");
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

        if ($this->hooks?->afterLockAcquired instanceof \Closure) {
            ($this->hooks->afterLockAcquired)($db, $groupKey, $beforeSession['pid'], $beforeSession['xactId']);
        }

        $this->verifyGroupFilesUnderLock($plan, $group['setIds'], $groupMigrations);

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
            $migName = is_string($m['migration'] ?? null) ? $m['migration'] : '';
            if ($migName === '') {
                continue;
            }
            if (isset($alreadySet[$migName])) {
                $groupAlready[] = $migName;
            } else {
                $pendingNames[] = $migName;
            }
        }

        $obs = [
            'ddlCount' => 0,
            'claimsCount' => 0,
            'journalCount' => 0,
            'ddlPid' => null,
            'ddlXactId' => null,
            'claimsPid' => null,
            'claimsXactId' => null,
            'journalPid' => null,
            'journalXactId' => null,
            'firstSplitMismatch' => null,
        ];

        if ($pendingNames !== []) {
            $groupApplied = $this->runPendingMigrations(
                $db,
                $plan,
                $group,
                $groupIndex,
                $groupKey,
                $groupMigrations,
                $pendingNames,
                $beforeSession,
                $obs,
                $sqlLog,
            );
        } else {
            $obs['ddlPid'] = $beforeSession['pid'];
            $obs['ddlXactId'] = $beforeSession['xactId'];
            $obs['journalPid'] = $beforeSession['pid'];
            $obs['journalXactId'] = $beforeSession['xactId'];
        }

        return [
            'group' => $groupKey,
            'scope' => $group['scope'],
            'lifecycle' => $group['lifecycle'],
            'setIds' => $group['setIds'],
            'database' => $beforeSession['database'],
            'schema' => $beforeSession['schema'],
            'owner' => $beforeSession['role'],
            'pidBefore' => $beforeSession['pid'],
            'pidDdl' => $obs['ddlPid'],
            'pidClaims' => $obs['claimsPid'],
            'pidJournal' => $obs['journalPid'],
            'xactBefore' => $beforeSession['xactId'],
            'xactDdl' => $obs['ddlXactId'],
            'xactClaims' => $obs['claimsXactId'],
            'xactJournal' => $obs['journalXactId'],
            'ddlCount' => $obs['ddlCount'],
            'claimsCount' => $obs['claimsCount'],
            'journalCount' => $obs['journalCount'],
            'appliedCount' => count($groupApplied),
            'alreadyAppliedCount' => count($groupAlready),
            'lockWaitMs' => $groupIndex === 0 ? round($outerLockWaitMs, 3) : 0.0,
            'lockHoldMs' => round((hrtime(true) - $groupStartNs) / 1_000_000.0, 3),
        ];
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  list<array<string, mixed>>  $groupMigrations
     * @param  list<string>  $pendingNames
     * @param  array{database: string, schema: string, role: string, pid: int, xactId: string}  $beforeSession
     * @param  array<string, mixed>  $obs
     * @param  list<string>  $sqlLog
     * @return list<string>
     */
    private function runPendingMigrations(
        Connection $db,
        SchemaPlan $plan,
        array $group,
        int $groupIndex,
        string $groupKey,
        array $groupMigrations,
        array $pendingNames,
        array $beforeSession,
        array &$obs,
        array &$sqlLog,
    ): array {
        $scope = SchemaScope::from($group['scope']);
        $journal = ModuleJournal::forScope($scope);
        $events = $db->getEventDispatcher();
        $inMigration = false;
        $currentMigrationName = '';

        $guardState = new stdClass;
        $guardState->active = true;
        $guardState->allowedConnection = $db;
        $guardState->expectedDatabase = $plan->database;
        $guardState->expectedSchema = $plan->schemaName;

        $firstSplitMismatch = null;
        $guardedConns = $this->lockGuard->armBeforeExecutingGuards($guardState, $firstSplitMismatch);

        $connectionListener = function (ConnectionEstablished $event) use ($guardState, $db, &$firstSplitMismatch, &$guardedConns): void {
            if (($guardState->active ?? false) === true && $event->connection !== $db) {
                $this->lockGuard->armSingleConnectionGuard($event->connection, $guardState, $firstSplitMismatch);
                $guardedConns[] = $event->connection;
                if ($event->connectionName !== '' && $event->connectionName !== $db->getName()) {
                    $this->db->purge($event->connectionName);
                }
                $firstSplitMismatch ??= [
                    'stage' => 'connection_established',
                    'connection' => $event->connectionName,
                ];
                throw new SchemaSplitConnectionException(
                    'split_connection',
                    "Migration attempted to establish foreign database connection '{$event->connectionName}' during governed apply.",
                    ['foreignConnection' => $event->connectionName, 'allowedConnection' => $db->getName()],
                );
            }
        };

        $queryListener = function (QueryExecuted $event) use ($db, $plan, $journal, $beforeSession, &$obs, &$firstSplitMismatch, &$sqlLog): void {
            $sql = trim($event->sql);
            $lower = strtolower($sql);
            if (str_contains($lower, 'pg_current_xact_id')) {
                return;
            }

            $isDdl = str_starts_with($lower, 'create ')
                || str_starts_with($lower, 'alter ')
                || str_starts_with($lower, 'drop ')
                || str_contains($lower, 'create table ')
                || str_contains($lower, 'alter table ');
            $isJournalInsert = $this->isTargetTableWrite($lower, 'migrations', ['insert']);
            $isClaimWrite = $this->isTargetTableWrite($lower, $journal->table(), ['insert', 'update']);

            if ($event->connection !== $db) {
                $foreignId = $this->lockGuard->readTransactionIdentity($event->connection);
                $firstSplitMismatch ??= [
                    'stage' => 'query_executed_foreign',
                    'connection' => $event->connectionName,
                    'pid' => $foreignId['pid'],
                    'xactId' => $foreignId['xactId'],
                    'sql' => $this->sanitizeSql($sql),
                ];
                if ($isDdl) {
                    $obs['ddlCount']++;
                    $obs['ddlPid'] = $foreignId['pid'];
                    $obs['ddlXactId'] = $foreignId['xactId'];
                    $sqlLog[] = '[foreign-connection:'.$event->connectionName.'] '.$this->sanitizeSql($sql);
                }

                return;
            }

            if ($isDdl || $isClaimWrite || $isJournalInsert) {
                $id = $this->lockGuard->readTransactionIdentity($db);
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
                    $obs['ddlCount']++;
                    $sqlLog[] = $this->sanitizeSql($sql);
                    if ($mismatch || $obs['ddlPid'] === null) {
                        $obs['ddlPid'] = $id['pid'];
                        $obs['ddlXactId'] = $id['xactId'];
                    }
                } elseif ($isClaimWrite) {
                    $obs['claimsCount']++;
                    if ($mismatch || $obs['claimsPid'] === null) {
                        $obs['claimsPid'] = $id['pid'];
                        $obs['claimsXactId'] = $id['xactId'];
                    }
                } elseif ($isJournalInsert) {
                    $obs['journalCount']++;
                    $sqlLog[] = $this->sanitizeSql($sql);
                    if ($mismatch || $obs['journalPid'] === null) {
                        $obs['journalPid'] = $id['pid'];
                        $obs['journalXactId'] = $id['xactId'];
                    }
                }
            }
        };

        $startedListener = static function (MigrationStarted $event) use (&$inMigration, &$currentMigrationName): void {
            if ($event->method === 'up') {
                $inMigration = true;
                $currentMigrationName = $event->name ?? '';
            }
        };

        $endedListener = function (MigrationEnded $event) use ($db, $groupKey, &$inMigration, &$currentMigrationName): void {
            if ($event->method === 'up') {
                $inMigration = false;
                if ($this->hooks?->afterDdlBeforeJournal instanceof \Closure) {
                    ($this->hooks->afterDdlBeforeJournal)($db, $groupKey, $currentMigrationName);
                }
            }
        };

        $this->lockGuard->attachListeners($events, $connectionListener, $queryListener, $startedListener, $endedListener);
        try {
            $connArg = $scope === SchemaScope::Dedicated ? null : $plan->connection;
            $groupApplied = $this->migrator->migrateSets($group['setIds'], $connArg);
        } finally {
            $guardState->active = false;
            $this->lockGuard->disarmBeforeExecutingGuards($guardedConns);
            $this->lockGuard->detachListeners($events, $connectionListener, $queryListener, $startedListener, $endedListener);
        }

        $obs['firstSplitMismatch'] = $firstSplitMismatch;
        $this->assertObservationsValid($beforeSession, $obs, $pendingNames, $group['lifecycle']);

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

        if ($group['lifecycle'] === SchemaLifecycle::Module->value) {
            $this->assertModuleClaimsRecorded($db, $plan->schemaName, $journal, $groupMigrations);
        }

        if ($this->hooks?->beforeCommit instanceof \Closure) {
            ($this->hooks->beforeCommit)($db, $groupKey);
        }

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

        return $groupApplied;
    }

    /**
     * @param  array{database: string, schema: string, role: string, pid: int, xactId: string}  $beforeSession
     * @param  array<string, mixed>  $obs
     * @param  list<string>  $pendingNames
     */
    private function assertObservationsValid(array $beforeSession, array $obs, array $pendingNames, string $lifecycle): void
    {
        if ($obs['firstSplitMismatch'] !== null) {
            throw new SchemaSplitConnectionException(
                'split_connection',
                'DDL, claims, or migrations journal violated single PostgreSQL backend PID/transaction invariant.',
                [
                    'before' => $beforeSession,
                    'firstMismatch' => $obs['firstSplitMismatch'],
                    'ddlPid' => $obs['ddlPid'],
                    'ddlXactId' => $obs['ddlXactId'],
                    'claimsPid' => $obs['claimsPid'],
                    'claimsXactId' => $obs['claimsXactId'],
                    'journalPid' => $obs['journalPid'],
                    'journalXactId' => $obs['journalXactId'],
                ],
            );
        }

        if (
            $obs['ddlCount'] < 1
            || $obs['ddlPid'] !== $beforeSession['pid']
            || $obs['ddlXactId'] !== $beforeSession['xactId']
            || $obs['journalCount'] < count($pendingNames)
            || $obs['journalPid'] !== $beforeSession['pid']
            || $obs['journalXactId'] !== $beforeSession['xactId']
        ) {
            throw new SchemaSplitConnectionException(
                'split_connection',
                'Missing or mismatched DDL/journal transaction observation on governed PostgreSQL connection.',
                [
                    'before' => $beforeSession,
                    'ddlCount' => $obs['ddlCount'],
                    'ddlPid' => $obs['ddlPid'],
                    'ddlXactId' => $obs['ddlXactId'],
                    'journalCount' => $obs['journalCount'],
                    'expectedJournalCount' => count($pendingNames),
                    'journalPid' => $obs['journalPid'],
                    'journalXactId' => $obs['journalXactId'],
                ],
            );
        }

        if (
            $lifecycle === SchemaLifecycle::Module->value
            && ($obs['claimsCount'] < 1 || $obs['claimsPid'] !== $beforeSession['pid'] || $obs['claimsXactId'] !== $beforeSession['xactId'])
        ) {
            throw new SchemaSplitConnectionException(
                'split_connection',
                'Module ownership claims in the expected scope were not observed on the same PostgreSQL backend PID and transaction.',
                [
                    'before' => $beforeSession,
                    'claimsCount' => $obs['claimsCount'],
                    'claimsPid' => $obs['claimsPid'],
                    'claimsXactId' => $obs['claimsXactId'],
                ],
            );
        }
    }

    /**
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

    /** @param list<array<string, mixed>> $groupMigrations */
    private function assertModuleClaimsRecorded(Connection $db, string $schema, ModuleJournal $journal, array $groupMigrations): void
    {
        $quotedSchema = '"'.str_replace('"', '""', $schema).'"';
        $owners = array_values(array_unique(array_map(static fn (array $m): string => (string) $m['owner'], $groupMigrations)));
        if ($owners === []) {
            return;
        }

        // All owners must have claims on the writer connection before commit.
        $table = $journal->table();
        $placeholders = implode(', ', array_fill(0, count($owners), '?'));
        $rows = $db->select(
            "SELECT DISTINCT module_name FROM {$quotedSchema}.\"{$table}\" WHERE module_name IN ({$placeholders})",
            $owners,
            false,
        );
        $recorded = [];
        foreach ($rows as $row) {
            if (is_object($row) && is_string($row->module_name ?? null)) {
                $recorded[] = $row->module_name;
            }
        }
        foreach (array_diff($owners, $recorded) as $owner) {
            throw new SchemaDriftException(
                'owner_mismatch',
                "Module '{$owner}' migrations completed without ownership claims in {$schema}.{$table}.",
                ['owner' => $owner, 'schema' => $schema, 'scope' => $journal->value],
            );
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
            $token = strtok($rest, ' (');
            if (
                str_starts_with($rest, '"'.$table.'"')
                || str_starts_with($rest, $table.' ')
                || str_starts_with($rest, $table.'(')
                || ($token !== false && str_contains($token, '."'.$table.'"'))
                || ($token !== false && str_contains($token, '.'.$table))
            ) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeSql(string $sql): string
    {
        return preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);
    }
}
