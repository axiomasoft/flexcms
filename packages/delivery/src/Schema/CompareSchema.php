<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use Closure;
use FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Enums\SchemaScope;
use PDO;
use stdClass;

/**
 * Read-only PostgreSQL 17 catalog & migration journal inspector and comparator.
 * Never mutates database state. Uses positional comparison where order matters (e.g., attnum).
 */
final readonly class CompareSchema
{
    public function __construct(
        private DatabaseManager $db,
        private SchemaMigrator $migrator,
    ) {}

    /**
     * Verifies actual PostgreSQL current_database() and current_schema() match the SchemaPlan target.
     * Shared by both CompareSchema and ApplySchema.
     *
     * @return array{database: string, schema: string, role: string, pid: int}
     *
     * @throws SchemaSplitConnectionException
     */
    public function assertTargetIdentity(SchemaPlan $plan, ?string $connectionName = null): array
    {
        $conn = $this->db->connection($connectionName ?? $plan->connection);
        $row = $conn->selectOne(
            'SELECT current_database() AS db, current_schema() AS schema_name, current_user AS role_name, pg_backend_pid() AS pid',
            [],
            false,
        );
        assert($row instanceof stdClass);

        $actualDb = (string) $row->db;
        $actualSchema = (string) ($row->schema_name ?? '');

        if ($actualDb !== $plan->database) {
            throw new SchemaSplitConnectionException(
                'foreign_database',
                "Connection '{$plan->connection}' resolved to database '{$actualDb}', expected '{$plan->database}'.",
                ['connection' => $plan->connection, 'expected' => $plan->database, 'actual' => $actualDb],
            );
        }

        if ($actualSchema !== $plan->schemaName) {
            throw new SchemaSplitConnectionException(
                'foreign_schema',
                "Connection '{$plan->connection}' resolved to schema '{$actualSchema}', expected '{$plan->schemaName}'.",
                ['connection' => $plan->connection, 'database' => $actualDb, 'expected' => $plan->schemaName, 'actual' => $actualSchema],
            );
        }

        return [
            'database' => $actualDb,
            'schema' => $actualSchema,
            'role' => (string) $row->role_name,
            'pid' => (int) $row->pid,
        ];
    }

    public function handle(SchemaPlan $plan, bool $useFreshConnection = false): SchemaDiff
    {
        $activeConnection = $plan->connection;
        $clonedConnection = null;

        if ($useFreshConnection) {
            $sourceConfig = $this->resolveFreshConnectionConfig($plan->connection);
            $cloneName = '__flexcms_verify_'.bin2hex(random_bytes(8));
            $cloneConfig = $sourceConfig;
            $cloneConfig['name'] = $cloneName;
            $existingOptions = is_array($cloneConfig['options'] ?? null) ? $cloneConfig['options'] : [];
            $existingOptions[PDO::ATTR_PERSISTENT] = false;
            $cloneConfig['options'] = $existingOptions;

            $this->db->connectUsing($cloneName, $cloneConfig, true);
            $activeConnection = $cloneName;
            $clonedConnection = $cloneName;
        }

        try {
            $this->assertTargetIdentity($plan, $activeConnection);

            $snapshot = $this->captureSnapshot($activeConnection, $plan->schemaName, $plan->connection);
            $plannedMigrations = $plan->migrationNames();
            $applied = $snapshot->appliedMigrationNames();

            $plannedLookup = array_fill_keys($plannedMigrations, true);
            $appliedLookup = array_fill_keys($applied, true);

            $journalApplied = [];
            $journalPending = [];
            foreach ($plannedMigrations as $m) {
                if (isset($appliedLookup[$m])) {
                    $journalApplied[] = $m;
                } else {
                    $journalPending[] = $m;
                }
            }

            $journalUnknown = [];
            foreach ($applied as $m) {
                if (! isset($plannedLookup[$m])) {
                    $journalUnknown[] = $m;
                }
            }

            // Cross-check Packman SchemaMigrator::status() for each scope in the plan (read-only)
            $scopes = array_values(array_unique(array_map(static fn (array $g): string => $g['scope'], $plan->groups)));
            foreach ($scopes as $scopeValue) {
                $scope = SchemaScope::from($scopeValue);
                $connArg = $scope === SchemaScope::Dedicated ? null : $activeConnection;
                foreach ($this->migrator->status($scope, $connArg) as $status) {
                    foreach ($status->unknown as $u) {
                        if (! in_array($u, $journalUnknown, true)) {
                            $journalUnknown[] = $u;
                        }
                    }
                }
            }
            sort($journalUnknown, SORT_STRING);

            $missing = [];
            $extra = [];
            $changed = [];
            $ownerMismatch = [];
            $expectedDigest = $plan->expectedCatalog?->catalogDigest;

            // Check invalid/unready indexes regardless of journal state.
            foreach ($snapshot->indexes as $table => $idxs) {
                foreach ($idxs as $idxName => $meta) {
                    if (($meta['indisvalid'] ?? true) !== true || ($meta['indisready'] ?? true) !== true) {
                        $changed[] = [
                            'kind' => 'index_invalid',
                            'table' => $table,
                            'name' => $idxName,
                            'setId' => $plan->tableOwners[$table] ?? null,
                            'indisvalid' => $meta['indisvalid'] ?? false,
                            'indisready' => $meta['indisready'] ?? false,
                        ];
                    }
                }
            }

            $state = $this->evaluateAndClassifyState(
                snapshot: $snapshot,
                plan: $plan,
                plannedMigrations: $plannedMigrations,
                journalApplied: $journalApplied,
                journalPending: $journalPending,
                journalUnknown: $journalUnknown,
                missing: $missing,
                extra: $extra,
                changed: $changed,
                ownerMismatch: $ownerMismatch,
            );

            $firstDifference = $this->pickFirstDifference($missing, $extra, $changed, $ownerMismatch);

            // Never report matches=true when expectedDigest is null (T02-R1-01).
            $matches = $state === SchemaDiff::STATE_APPLIED_CLEAN
                && $expectedDigest !== null
                && hash_equals($expectedDigest, $snapshot->catalogDigest)
                && $missing === []
                && $extra === []
                && $changed === []
                && $ownerMismatch === []
                && $journalPending === []
                && $journalUnknown === []
                && $snapshot->journalDuplicates === [];

            return new SchemaDiff(
                matches: $matches,
                state: $state,
                connection: $plan->connection,
                database: $snapshot->database,
                schema: $snapshot->schema,
                actualDigest: $snapshot->catalogDigest,
                expectedDigest: $expectedDigest,
                missing: $missing,
                extra: $extra,
                changed: $changed,
                ownerMismatch: $ownerMismatch,
                journalApplied: $journalApplied,
                journalPending: $journalPending,
                journalUnknown: $journalUnknown,
                journalDuplicates: $snapshot->journalDuplicates,
                firstDifference: $firstDifference,
                snapshot: $snapshot,
            );
        } finally {
            if ($clonedConnection !== null) {
                $this->db->purge($clonedConnection);
            }
        }
    }

    /**
     * N02 comparison: compares actual database catalog against an independently replayed clean database.
     */
    public function compareSnapshots(
        SchemaCatalogSnapshot $actual,
        SchemaCatalogSnapshot $expected,
        SchemaPlan $plan,
    ): SchemaDiff {
        $missing = [];
        $extra = [];
        $changed = [];
        $ownerMismatch = [];

        $this->diffCatalogs(
            actual: $actual,
            expected: $expected,
            tableOwners: $plan->tableOwners,
            missing: $missing,
            extra: $extra,
            changed: $changed,
            ownerMismatch: $ownerMismatch,
        );

        $planned = $plan->migrationNames();
        $applied = $actual->appliedMigrationNames();
        $appliedLookup = array_fill_keys($applied, true);
        $plannedLookup = array_fill_keys($planned, true);

        $journalApplied = array_values(array_filter($planned, static fn (string $m): bool => isset($appliedLookup[$m])));
        $journalPending = array_values(array_filter($planned, static fn (string $m): bool => ! isset($appliedLookup[$m])));
        $journalUnknown = array_values(array_filter($applied, static fn (string $m): bool => ! isset($plannedLookup[$m])));
        sort($journalUnknown, SORT_STRING);

        $firstDifference = $this->pickFirstDifference($missing, $extra, $changed, $ownerMismatch);
        $digestMatches = hash_equals($expected->catalogDigest, $actual->catalogDigest);
        $clean = $digestMatches
            && $missing === []
            && $extra === []
            && $changed === []
            && $ownerMismatch === []
            && $journalPending === []
            && $journalUnknown === []
            && $actual->journalDuplicates === [];

        return new SchemaDiff(
            matches: $clean,
            state: $clean ? SchemaDiff::STATE_APPLIED_CLEAN : SchemaDiff::STATE_STRUCTURE_MISMATCH,
            connection: $actual->connection,
            database: $actual->database,
            schema: $actual->schema,
            actualDigest: $actual->catalogDigest,
            expectedDigest: $expected->catalogDigest,
            missing: $missing,
            extra: $extra,
            changed: $changed,
            ownerMismatch: $ownerMismatch,
            journalApplied: $journalApplied,
            journalPending: $journalPending,
            journalUnknown: $journalUnknown,
            journalDuplicates: $actual->journalDuplicates,
            firstDifference: $firstDifference,
            snapshot: $actual,
        );
    }

    /**
     * Resolves the current live connection config from DatabaseManager's own Application config
     * (so post-boot config overrides on an existing connection alias are never stale), falling back
     * to the connection's cached config array for dynamically registered connections.
     *
     * @return array<string, mixed>
     */
    private function resolveFreshConnectionConfig(string $connectionName): array
    {
        try {
            $reader = Closure::bind(
                static fn (DatabaseManager $manager, string $name): array => $manager->configuration($name),
                null,
                DatabaseManager::class,
            );
            if ($reader !== null) {
                /** @var array<string, mixed> $cfg */
                $cfg = $reader($this->db, $connectionName);

                return $cfg;
            }
        } catch (InvalidArgumentException) {
            // Fall through to connection's own config array for connectUsing()-only connections.
        }

        $fallback = $this->db->connection($connectionName)->getConfig();

        return is_array($fallback) ? $fallback : [];
    }

    /**
     * Captures the full normalized PostgreSQL 17 catalog following plan/examples/migrations/10-catalog.sql.example.
     */
    public function captureSnapshot(string $connection, string $schema = 'public', ?string $reportedConnection = null): SchemaCatalogSnapshot
    {
        $db = $this->db->connection($connection);

        $sessRow = $db->selectOne(
            "SELECT current_database() AS db, current_schema() AS schema_name, current_user AS role_name,
                    pg_backend_pid() AS pid, current_setting('server_version_num') AS server_version_num,
                    current_setting('block_size') AS block_size, pg_is_in_recovery() AS in_recovery,
                    current_setting('transaction_isolation') AS transaction_isolation",
            [],
            false,
        );
        assert($sessRow instanceof stdClass);

        $session = [
            'database' => (string) $sessRow->db,
            'schema' => (string) ($sessRow->schema_name ?? $schema),
            'role' => (string) $sessRow->role_name,
            'pid' => (int) $sessRow->pid,
            'server_version_num' => (string) $sessRow->server_version_num,
            'block_size' => (string) $sessRow->block_size,
            'in_recovery' => (bool) $sessRow->in_recovery,
            'transaction_isolation' => (string) $sessRow->transaction_isolation,
        ];

        $relations = [];
        foreach ($db->select(
            "SELECT n.nspname, c.relname, c.relkind::text AS relkind, pg_get_userbyid(c.relowner) AS role_name,
                    c.relpersistence::text AS relpersistence, c.relrowsecurity, c.relforcerowsecurity,
                    COALESCE(ARRAY(SELECT x::text FROM unnest(c.relacl) AS x ORDER BY 1), ARRAY[]::text[]) AS acl_sorted
               FROM pg_catalog.pg_class c
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ?
              ORDER BY n.nspname, c.relkind, c.relname",
            [$schema],
            false,
        ) as $row) {
            if ($row->relkind === 'i' || $row->relkind === 'I') {
                continue; // Indexes are tracked in the dedicated indexes section
            }
            $relations[(string) $row->relname] = [
                'nspname' => (string) $row->nspname,
                'relkind' => (string) $row->relkind,
                'role_name' => (string) $row->role_name,
                'relpersistence' => (string) $row->relpersistence,
                'relrowsecurity' => (bool) $row->relrowsecurity,
                'relforcerowsecurity' => (bool) $row->relforcerowsecurity,
                'relacl' => (string) ($row->acl_sorted ?? '{}'),
            ];
        }
        ksort($relations, SORT_STRING);

        $columns = [];
        foreach ($db->select(
            "SELECT c.relname, a.attnum, a.attname,
                    pg_catalog.format_type(a.atttypid, a.atttypmod) AS data_type,
                    a.attnotnull, a.attidentity::text AS attidentity, a.attgenerated::text AS attgenerated,
                    coll.collname, pg_get_expr(d.adbin, d.adrelid) AS default_expression
               FROM pg_catalog.pg_attribute a
               JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
               LEFT JOIN pg_catalog.pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
               LEFT JOIN pg_catalog.pg_collation coll ON coll.oid = a.attcollation
              WHERE n.nspname = ? AND c.relkind IN ('r','p','v','m')
                AND a.attnum > 0 AND NOT a.attisdropped
              ORDER BY c.relname, a.attnum",
            [$schema],
            false,
        ) as $row) {
            $columns[(string) $row->relname][] = [
                'attname' => (string) $row->attname,
                'data_type' => (string) $row->data_type,
                'attnotnull' => (bool) $row->attnotnull,
                'attidentity' => (string) ($row->attidentity ?? ''),
                'attgenerated' => (string) ($row->attgenerated ?? ''),
                'collname' => $row->collname !== null ? (string) $row->collname : null,
                'default_expression' => $row->default_expression !== null ? (string) $row->default_expression : null,
            ];
        }
        ksort($columns, SORT_STRING);

        $constraints = [];
        foreach ($db->select(
            "SELECT c.relname, k.conname, k.contype::text AS contype, k.convalidated, k.condeferrable, k.condeferred,
                    pg_get_constraintdef(k.oid, false) AS definition
               FROM pg_catalog.pg_constraint k
               JOIN pg_catalog.pg_class c ON c.oid = k.conrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ?
              ORDER BY c.relname, k.conname",
            [$schema],
            false,
        ) as $row) {
            $constraints[(string) $row->relname][(string) $row->conname] = [
                'contype' => (string) $row->contype,
                'convalidated' => (bool) $row->convalidated,
                'condeferrable' => (bool) $row->condeferrable,
                'condeferred' => (bool) $row->condeferred,
                'definition' => (string) $row->definition,
            ];
        }
        ksort($constraints, SORT_STRING);

        $indexes = [];
        foreach ($db->select(
            "SELECT c.relname, i.relname AS index_name,
                    x.indisprimary, x.indisunique, x.indnullsnotdistinct, x.indisready, x.indisvalid,
                    pg_get_indexdef(i.oid) AS definition, pg_get_expr(x.indpred, x.indrelid) AS predicate
               FROM pg_catalog.pg_index x
               JOIN pg_catalog.pg_class c ON c.oid = x.indrelid
               JOIN pg_catalog.pg_class i ON i.oid = x.indexrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ?
              ORDER BY c.relname, i.relname",
            [$schema],
            false,
        ) as $row) {
            $indexes[(string) $row->relname][(string) $row->index_name] = [
                'indisprimary' => (bool) $row->indisprimary,
                'indisunique' => (bool) $row->indisunique,
                'indnullsnotdistinct' => (bool) $row->indnullsnotdistinct,
                'indisready' => (bool) $row->indisready,
                'indisvalid' => (bool) $row->indisvalid,
                'definition' => (string) $row->definition,
                'predicate' => $row->predicate !== null ? (string) $row->predicate : null,
            ];
        }
        ksort($indexes, SORT_STRING);

        $triggers = [];
        foreach ($db->select(
            "SELECT c.relname, t.tgname, t.tgenabled::text AS tgenabled, pg_get_triggerdef(t.oid, false) AS definition
               FROM pg_catalog.pg_trigger t
               JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ? AND NOT t.tgisinternal
              ORDER BY c.relname, t.tgname",
            [$schema],
            false,
        ) as $row) {
            $triggers[(string) $row->relname][(string) $row->tgname] = [
                'tgenabled' => (string) $row->tgenabled,
                'definition' => (string) $row->definition,
            ];
        }
        ksort($triggers, SORT_STRING);

        $functions = [];
        foreach ($db->select(
            "SELECT p.proname, pg_get_function_identity_arguments(p.oid) AS arguments,
                    pg_get_userbyid(p.proowner) AS role_name, p.prosecdef, p.proconfig,
                    pg_get_functiondef(p.oid) AS definition
               FROM pg_catalog.pg_proc p
               JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
              WHERE n.nspname = ? AND p.prokind IN ('f','p')
              ORDER BY p.proname, arguments",
            [$schema],
            false,
        ) as $row) {
            $sig = ((string) $row->proname).'('.((string) $row->arguments).')';
            $functions[$sig] = [
                'role_name' => (string) $row->role_name,
                'prosecdef' => (bool) $row->prosecdef,
                'proconfig' => $row->proconfig !== null ? (string) $row->proconfig : null,
                'bodySha256' => hash('sha256', (string) $row->definition),
            ];
        }
        ksort($functions, SORT_STRING);

        // Qualify migrations and mod_records explicitly with the target schema (T02-R1-06).
        $quotedSchema = '"'.str_replace('"', '""', $schema).'"';

        $hasJournalTable = isset($relations['migrations']);
        $journal = [];
        $journalDuplicates = [];
        if ($hasJournalTable) {
            foreach ($db->select("SELECT migration, batch FROM {$quotedSchema}.\"migrations\" ORDER BY batch, id", [], false) as $row) {
                $journal[] = ['migration' => (string) $row->migration, 'batch' => (int) $row->batch];
            }
            foreach ($db->select("SELECT migration FROM {$quotedSchema}.\"migrations\" GROUP BY migration HAVING count(*) <> 1 ORDER BY migration", [], false) as $row) {
                $journalDuplicates[] = (string) $row->migration;
            }
        }

        $hasModuleRecordsTable = isset($relations['mod_records']);
        $moduleRecords = [];
        if ($hasModuleRecordsTable) {
            foreach ($db->select(
                "SELECT module_name, record_type, reference
                   FROM {$quotedSchema}.\"mod_records\"
                  WHERE record_type IN ('table','column','index')
                  ORDER BY record_type, reference, module_name",
                [],
                false,
            ) as $row) {
                $moduleRecords[] = [
                    'module_name' => (string) $row->module_name,
                    'record_type' => (string) $row->record_type,
                    'reference' => (string) $row->reference,
                ];
            }
        }

        $normalized = [
            'relations' => $relations,
            'columns' => $columns,
            'constraints' => $constraints,
            'indexes' => $indexes,
            'triggers' => $triggers,
            'functions' => $functions,
            'moduleRecords' => $moduleRecords,
        ];

        return new SchemaCatalogSnapshot(
            connection: $reportedConnection ?? $connection,
            database: $session['database'],
            schema: $schema,
            session: $session,
            relations: $relations,
            columns: $columns,
            constraints: $constraints,
            indexes: $indexes,
            triggers: $triggers,
            functions: $functions,
            hasJournalTable: $hasJournalTable,
            journal: $journal,
            journalDuplicates: $journalDuplicates,
            hasModuleRecordsTable: $hasModuleRecordsTable,
            moduleRecords: $moduleRecords,
            catalogDigest: SchemaCatalogSnapshot::computeDigest($normalized),
        );
    }

    /**
     * Evaluates diffs against the appropriate baseline (previous, intermediate prefix, or expected final catalog)
     * and classifies the 5-row state matrix from T02.md plus baseline_missing.
     *
     * @param  list<string>  $plannedMigrations
     * @param  list<string>  $journalApplied
     * @param  list<string>  $journalPending
     * @param  list<string>  $journalUnknown
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     */
    private function evaluateAndClassifyState(
        SchemaCatalogSnapshot $snapshot,
        SchemaPlan $plan,
        array $plannedMigrations,
        array $journalApplied,
        array $journalPending,
        array $journalUnknown,
        array &$missing,
        array &$extra,
        array &$changed,
        array &$ownerMismatch,
    ): string {
        if ($snapshot->journalDuplicates !== [] || $journalUnknown !== [] || $changed !== []) {
            return SchemaDiff::STATE_STRUCTURE_MISMATCH;
        }

        $actualTables = $snapshot->schemaTables();
        $actualTableSet = array_fill_keys($actualTables, true);
        $plannedTables = array_keys($plan->tableOwners);
        sort($plannedTables, SORT_STRING);

        // Case 1: No planned migrations recorded in journal yet.
        if ($journalApplied === []) {
            if ($plan->previousCatalog !== null) {
                if (hash_equals($plan->previousCatalog->catalogDigest, $snapshot->catalogDigest)) {
                    return SchemaDiff::STATE_BEFORE_CLEAN;
                }
                if ($plan->expectedCatalog !== null && hash_equals($plan->expectedCatalog->catalogDigest, $snapshot->catalogDigest)) {
                    return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
                }
                $this->diffCatalogs($snapshot, $plan->previousCatalog, $plan->tableOwners, $missing, $extra, $changed, $ownerMismatch);

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            $existingPlanned = [];
            foreach ($plannedTables as $tbl) {
                if (isset($actualTableSet[$tbl])) {
                    $existingPlanned[] = $tbl;
                    $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $plan->tableOwners[$tbl] ?? null];
                }
            }
            if ($existingPlanned !== []) {
                return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
            }

            if ($actualTables !== []) {
                foreach ($actualTables as $tbl) {
                    $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => null];
                }

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            return SchemaDiff::STATE_BEFORE_CLEAN;
        }

        // Case 2: All planned migrations are recorded in journal.
        if ($journalPending === []) {
            if ($plan->expectedCatalog === null) {
                foreach ($plannedTables as $tbl) {
                    if (! isset($actualTableSet[$tbl])) {
                        $missing[] = [
                            'kind' => 'relation',
                            'name' => $tbl,
                            'setId' => $plan->tableOwners[$tbl] ?? null,
                        ];
                    }
                }
                if ($missing !== []) {
                    return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                }

                // Refuse to report applied_clean without an expected catalog baseline (T02-R1-01).
                return SchemaDiff::STATE_BASELINE_MISSING;
            }

            $this->diffCatalogs(
                actual: $snapshot,
                expected: $plan->expectedCatalog,
                tableOwners: $plan->tableOwners,
                missing: $missing,
                extra: $extra,
                changed: $changed,
                ownerMismatch: $ownerMismatch,
            );

            if ($ownerMismatch !== [] || $changed !== [] || $extra !== []) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if ($missing !== []) {
                foreach ($missing as $item) {
                    if (($item['kind'] ?? '') === 'relation') {
                        return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                    }
                }

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if (! hash_equals($plan->expectedCatalog->catalogDigest, $snapshot->catalogDigest)) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            return SchemaDiff::STATE_APPLIED_CLEAN;
        }

        // Case 3: Partial prefix (some planned migrations applied, some pending).
        $sortedApplied = $journalApplied;
        sort($sortedApplied, SORT_STRING);
        $prefixKey = hash('sha256', json_encode($sortedApplied, JSON_THROW_ON_ERROR));
        $prevMatchesPrefix = false;
        if ($plan->previousCatalog !== null) {
            $prevNames = $plan->previousCatalog->appliedMigrationNames();
            sort($prevNames, SORT_STRING);
            $prevMatchesPrefix = $prevNames === $sortedApplied;
        }
        // A new module may sort ahead of an installed one. Only an exact prior
        // release journal AND its verified catalog can justify a non-prefix upgrade.
        if (!$prevMatchesPrefix && array_slice($plannedMigrations, 0, count($journalApplied)) !== $journalApplied) {
            return SchemaDiff::STATE_STRUCTURE_MISMATCH;
        }
        $prefixExpected = $plan->intermediateCatalogs[$prefixKey]
            ?? ($prevMatchesPrefix ? $plan->previousCatalog : null);

        if ($prefixExpected !== null) {
            $this->diffCatalogs(
                actual: $snapshot,
                expected: $prefixExpected,
                tableOwners: $plan->tableOwners,
                missing: $missing,
                extra: $extra,
                changed: $changed,
                ownerMismatch: $ownerMismatch,
            );

            if ($ownerMismatch !== [] || $changed !== [] || $extra !== []) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if ($missing !== []) {
                foreach ($missing as $item) {
                    if (($item['kind'] ?? '') === 'relation') {
                        return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                    }
                }

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if (! hash_equals($prefixExpected->catalogDigest, $snapshot->catalogDigest)) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            return SchemaDiff::STATE_PARTIAL_PREFIX;
        }

        // Never accept an unverified partial prefix as continuable partial_prefix (T02-R1-01):
        // check obvious missing/extra planned tables for clear diagnostics, then fail closed.
        $appliedSet = array_fill_keys($journalApplied, true);
        $expectedAppliedTables = [];
        foreach ($plan->migrations as $m) {
            $isApplied = isset($appliedSet[$m['migration']]);
            foreach ($m['tables'] as $tbl) {
                if ($isApplied) {
                    $expectedAppliedTables[$tbl] = true;
                    if (! isset($actualTableSet[$tbl])) {
                        $missing[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $m['setId']];

                        return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                    }
                } elseif (isset($actualTableSet[$tbl])) {
                    $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $m['setId']];

                    return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
                }
            }
        }
        foreach ($actualTables as $tbl) {
            if (! isset($expectedAppliedTables[$tbl])) {
                $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $plan->tableOwners[$tbl] ?? null];

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
        }

        if ($plan->intermediateCatalogs !== []) {
            return SchemaDiff::STATE_STRUCTURE_MISMATCH;
        }

        return SchemaDiff::STATE_BASELINE_MISSING;
    }

    /**
     * @param  array<string, string>  $tableOwners
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     */
    private function diffCatalogs(
        SchemaCatalogSnapshot $actual,
        SchemaCatalogSnapshot $expected,
        array $tableOwners,
        array &$missing,
        array &$extra,
        array &$changed,
        array &$ownerMismatch,
    ): void {
        // 1. Relations & owners
        foreach ($expected->relations as $name => $expMeta) {
            if (! isset($actual->relations[$name])) {
                $missing[] = ['kind' => 'relation', 'name' => $name, 'setId' => $tableOwners[$name] ?? null];
                continue;
            }
            $actMeta = $actual->relations[$name];
            if ($actMeta['role_name'] !== $expMeta['role_name']) {
                $ownerMismatch[] = [
                    'kind' => 'relation_owner',
                    'name' => $name,
                    'setId' => $tableOwners[$name] ?? null,
                    'expected' => $expMeta['role_name'],
                    'actual' => $actMeta['role_name'],
                ];
            }
            if ($actMeta !== $expMeta && $actMeta['role_name'] === $expMeta['role_name']) {
                $changed[] = [
                    'kind' => 'relation',
                    'name' => $name,
                    'setId' => $tableOwners[$name] ?? null,
                    'expected' => $expMeta,
                    'actual' => $actMeta,
                ];
            }
        }
        foreach ($actual->relations as $name => $actMeta) {
            if (! isset($expected->relations[$name])) {
                $extra[] = ['kind' => 'relation', 'name' => $name, 'setId' => $tableOwners[$name] ?? null];
            }
        }

        // 2. Columns — ORDER-SENSITIVE positional check (no unordered array_diff!)
        $allTables = array_values(array_unique([...array_keys($expected->columns), ...array_keys($actual->columns)]));
        sort($allTables, SORT_STRING);
        foreach ($allTables as $table) {
            $expCols = $expected->columns[$table] ?? [];
            $actCols = $actual->columns[$table] ?? [];
            $expByName = [];
            foreach ($expCols as $pos => $col) {
                $expByName[$col['attname']] = ['pos' => $pos, 'col' => $col];
            }
            $actByName = [];
            foreach ($actCols as $pos => $col) {
                $actByName[$col['attname']] = ['pos' => $pos, 'col' => $col];
            }

            foreach ($expCols as $pos => $expCol) {
                $colName = $expCol['attname'];
                if (! isset($actByName[$colName])) {
                    $missing[] = [
                        'kind' => 'column',
                        'table' => $table,
                        'name' => "{$table}.{$colName}",
                        'setId' => $tableOwners[$table] ?? null,
                    ];
                    continue;
                }
                if ($actByName[$colName]['col'] !== $expCol || $actByName[$colName]['pos'] !== $pos) {
                    $changed[] = [
                        'kind' => 'column',
                        'table' => $table,
                        'name' => "{$table}.{$colName}",
                        'setId' => $tableOwners[$table] ?? null,
                        'expectedPos' => $pos,
                        'actualPos' => $actByName[$colName]['pos'],
                        'expected' => $expCol,
                        'actual' => $actByName[$colName]['col'],
                    ];
                }
            }
            foreach ($actCols as $actCol) {
                $colName = $actCol['attname'];
                if (! isset($expByName[$colName])) {
                    $extra[] = [
                        'kind' => 'column',
                        'table' => $table,
                        'name' => "{$table}.{$colName}",
                        'setId' => $tableOwners[$table] ?? null,
                    ];
                }
            }
        }

        // 3. Constraints, Indexes, Triggers
        foreach ([
            'constraint' => [$actual->constraints, $expected->constraints],
            'index' => [$actual->indexes, $expected->indexes],
            'trigger' => [$actual->triggers, $expected->triggers],
        ] as $kind => [$actMap, $expMap]) {
            $tables = array_values(array_unique([...array_keys($expMap), ...array_keys($actMap)]));
            sort($tables, SORT_STRING);
            foreach ($tables as $table) {
                $expItems = $expMap[$table] ?? [];
                $actItems = $actMap[$table] ?? [];
                foreach ($expItems as $itemName => $expDef) {
                    if (! isset($actItems[$itemName])) {
                        $missing[] = [
                            'kind' => $kind,
                            'table' => $table,
                            'name' => $itemName,
                            'setId' => $tableOwners[$table] ?? null,
                        ];
                    } elseif ($actItems[$itemName] !== $expDef) {
                        $changed[] = [
                            'kind' => $kind,
                            'table' => $table,
                            'name' => $itemName,
                            'setId' => $tableOwners[$table] ?? null,
                            'expected' => $expDef,
                            'actual' => $actItems[$itemName],
                        ];
                    }
                }
                foreach ($actItems as $itemName => $actDef) {
                    if (! isset($expItems[$itemName])) {
                        $extra[] = [
                            'kind' => $kind,
                            'table' => $table,
                            'name' => $itemName,
                            'setId' => $tableOwners[$table] ?? null,
                        ];
                    }
                }
            }
        }

        // 4. Functions
        foreach ($expected->functions as $sig => $expFn) {
            if (! isset($actual->functions[$sig])) {
                $missing[] = ['kind' => 'function', 'name' => $sig, 'setId' => null];
            } elseif ($actual->functions[$sig]['role_name'] !== $expFn['role_name']) {
                $ownerMismatch[] = [
                    'kind' => 'function_owner',
                    'name' => $sig,
                    'expected' => $expFn['role_name'],
                    'actual' => $actual->functions[$sig]['role_name'],
                ];
            } elseif ($actual->functions[$sig] !== $expFn) {
                $changed[] = [
                    'kind' => 'function',
                    'name' => $sig,
                    'expected' => $expFn,
                    'actual' => $actual->functions[$sig],
                ];
            }
        }
        foreach ($actual->functions as $sig => $actFn) {
            if (! isset($expected->functions[$sig])) {
                $extra[] = ['kind' => 'function', 'name' => $sig, 'setId' => null];
            }
        }

        // 5. Module ownership records (mod_records)
        $expMod = [];
        foreach ($expected->moduleRecords as $rec) {
            $expMod[$rec['record_type'].':'.$rec['reference']] = $rec['module_name'];
        }
        $actMod = [];
        foreach ($actual->moduleRecords as $rec) {
            $actMod[$rec['record_type'].':'.$rec['reference']] = $rec['module_name'];
        }
        foreach ($expMod as $key => $expOwner) {
            if (! isset($actMod[$key])) {
                $ownerMismatch[] = ['kind' => 'mod_record_missing', 'name' => $key, 'expected' => $expOwner, 'actual' => null];
            } elseif ($actMod[$key] !== $expOwner) {
                $ownerMismatch[] = ['kind' => 'mod_record_owner', 'name' => $key, 'expected' => $expOwner, 'actual' => $actMod[$key]];
            }
        }
        foreach ($actMod as $key => $actOwner) {
            if (! isset($expMod[$key])) {
                $ownerMismatch[] = ['kind' => 'mod_record_extra', 'name' => $key, 'expected' => null, 'actual' => $actOwner];
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     * @return ?array<string, mixed>
     */
    private function pickFirstDifference(array $missing, array $extra, array $changed, array $ownerMismatch): ?array
    {
        if ($extra !== []) {
            return ['category' => 'extra', ...$extra[0]];
        }
        if ($missing !== []) {
            return ['category' => 'missing', ...$missing[0]];
        }
        if ($changed !== []) {
            return ['category' => 'changed', ...$changed[0]];
        }
        if ($ownerMismatch !== []) {
            return ['category' => 'ownerMismatch', ...$ownerMismatch[0]];
        }

        return null;
    }
}
