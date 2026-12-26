<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use Closure;
use FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use stdClass;

/**
 * Read-only PostgreSQL 17 catalog, migration journal, and module record introspector.
 */
final readonly class PgCatalogIntrospector
{
    public function __construct(
        private DatabaseManager $db,
    ) {}

    /**
     * Verifies actual PostgreSQL current_database() and current_schema() match the SchemaPlan target.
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

    /**
     * Resolves the current live connection config from DatabaseManager's own Application config,
     * falling back to the connection's cached config array for dynamically registered connections.
     *
     * @return array<string, mixed>
     */
    public function resolveFreshConnectionConfig(string $connectionName): array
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
                continue;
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
}
