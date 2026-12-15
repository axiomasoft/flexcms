<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use Illuminate\Database\DatabaseManager;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Enums\SchemaScope;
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

    public function handle(SchemaPlan $plan): SchemaDiff
    {
        $snapshot = $this->captureSnapshot($plan->connection, $plan->schemaName);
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
            $connArg = $scope === SchemaScope::Dedicated ? null : $plan->connection;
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
        $expectedDigest = null;

        // Check invalid/unready indexes regardless of whether an expected catalog baseline exists.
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

        if ($plan->expectedCatalog !== null) {
            $expectedDigest = $plan->expectedCatalog->catalogDigest;
            $this->diffCatalogs(
                actual: $snapshot,
                expected: $plan->expectedCatalog,
                tableOwners: $plan->tableOwners,
                missing: $missing,
                extra: $extra,
                changed: $changed,
                ownerMismatch: $ownerMismatch,
            );
        } else {
            // Without a full replay baseline, verify planned tables exist when migrations are applied,
            // and do not exist before migrations are applied.
            $actualTables = $snapshot->schemaTables();
            $actualTableSet = array_fill_keys($actualTables, true);
            $plannedTables = array_keys($plan->tableOwners);
            sort($plannedTables, SORT_STRING);

            if ($journalApplied !== [] && $journalPending === []) {
                foreach ($plannedTables as $tbl) {
                    if (! isset($actualTableSet[$tbl])) {
                        $missing[] = [
                            'kind' => 'table',
                            'name' => $tbl,
                            'setId' => $plan->tableOwners[$tbl] ?? null,
                        ];
                    }
                }
            }
        }

        $firstDifference = $this->pickFirstDifference($missing, $extra, $changed, $ownerMismatch);
        $state = $this->classifyState(
            snapshot: $snapshot,
            plan: $plan,
            journalApplied: $journalApplied,
            journalPending: $journalPending,
            journalUnknown: $journalUnknown,
            missing: $missing,
            extra: $extra,
            changed: $changed,
            ownerMismatch: $ownerMismatch,
        );

        $matches = $state === SchemaDiff::STATE_APPLIED_CLEAN
            && $missing === []
            && $extra === []
            && $changed === []
            && $ownerMismatch === []
            && $journalPending === []
            && $journalUnknown === []
            && $snapshot->journalDuplicates === []
            && ($expectedDigest === null || hash_equals($expectedDigest, $snapshot->catalogDigest));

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
     * Captures the full normalized PostgreSQL 17 catalog following plan/examples/migrations/10-catalog.sql.example.
     */
    public function captureSnapshot(string $connection, string $schema = 'public'): SchemaCatalogSnapshot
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

        $hasJournalTable = isset($relations['migrations']);
        $journal = [];
        $journalDuplicates = [];
        if ($hasJournalTable) {
            foreach ($db->select('SELECT migration, batch FROM migrations ORDER BY batch, id', [], false) as $row) {
                $journal[] = ['migration' => (string) $row->migration, 'batch' => (int) $row->batch];
            }
            foreach ($db->select('SELECT migration FROM migrations GROUP BY migration HAVING count(*) <> 1 ORDER BY migration', [], false) as $row) {
                $journalDuplicates[] = (string) $row->migration;
            }
        }

        $hasModuleRecordsTable = isset($relations['mod_records']);
        $moduleRecords = [];
        if ($hasModuleRecordsTable) {
            foreach ($db->select(
                "SELECT module_name, record_type, reference
                   FROM mod_records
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
            connection: $connection,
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
     * Evaluates the 5-row state matrix from T02.md.
     *
     * @param  list<string>  $journalApplied
     * @param  list<string>  $journalPending
     * @param  list<string>  $journalUnknown
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     */
    private function classifyState(
        SchemaCatalogSnapshot $snapshot,
        SchemaPlan $plan,
        array $journalApplied,
        array $journalPending,
        array $journalUnknown,
        array $missing,
        array $extra,
        array $changed,
        array $ownerMismatch,
    ): string {
        if ($snapshot->journalDuplicates !== [] || $journalUnknown !== [] || $ownerMismatch !== [] || $changed !== []) {
            return SchemaDiff::STATE_STRUCTURE_MISMATCH;
        }

        $actualTables = $snapshot->schemaTables();
        $actualTableSet = array_fill_keys($actualTables, true);
        $plannedTables = array_keys($plan->tableOwners);

        // Check if any planned tables exist when no planned migrations are recorded in journal.
        if ($journalApplied === []) {
            $anyPlannedTableExists = false;
            foreach ($plannedTables as $tbl) {
                if (isset($actualTableSet[$tbl])) {
                    $anyPlannedTableExists = true;
                    break;
                }
            }

            if ($plan->previousCatalog !== null) {
                if (hash_equals($plan->previousCatalog->catalogDigest, $snapshot->catalogDigest)) {
                    return SchemaDiff::STATE_BEFORE_CLEAN;
                }
                if ($plan->expectedCatalog !== null && hash_equals($plan->expectedCatalog->catalogDigest, $snapshot->catalogDigest)) {
                    return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
                }

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            if ($anyPlannedTableExists) {
                return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
            }

            return $actualTables === [] ? SchemaDiff::STATE_BEFORE_CLEAN : SchemaDiff::STATE_BEFORE_CLEAN;
        }

        // All planned migrations are in journal
        if ($journalPending === []) {
            if ($missing !== [] && $extra === []) {
                // Journal has entries, but expected tables are missing -> Before snapshot + Has journal entry!
                return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
            }
            if ($missing !== [] || $extra !== []) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if ($plan->expectedCatalog !== null && ! hash_equals($plan->expectedCatalog->catalogDigest, $snapshot->catalogDigest)) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            return SchemaDiff::STATE_APPLIED_CLEAN;
        }

        // Some planned migrations are applied and some are pending (e.g., v1 -> v2 upgrade or partial prefix)
        // Verify that the applied set is a valid prefix of planned migrations and their created tables exist.
        $planned = $plan->migrationNames();
        $appliedSet = array_fill_keys($journalApplied, true);
        foreach ($plan->migrations as $m) {
            $isApplied = isset($appliedSet[$m['migration']]);
            foreach ($m['tables'] as $tbl) {
                if ($isApplied && ! isset($actualTableSet[$tbl])) {
                    return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                }
                if (! $isApplied && isset($actualTableSet[$tbl])) {
                    return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
                }
            }
        }

        return SchemaDiff::STATE_PARTIAL_PREFIX;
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
