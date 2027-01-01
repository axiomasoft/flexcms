<?php

declare(strict_types=1);

namespace Flex\Schema\Introspection;

use Closure;
use Flex\Schema\Data\ModuleOwnership;
use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Enums\ModuleJournal;
use Flex\Schema\Exceptions\SchemaSplitConnectionException;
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

        $actualDb = is_string($row->db ?? null) ? $row->db : '';
        $actualSchema = is_string($row->schema_name ?? null) ? $row->schema_name : '';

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
            'role' => is_string($row->role_name ?? null) ? $row->role_name : '',
            'pid' => is_numeric($row->pid ?? null) ? (int) $row->pid : 0,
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
            /** @var array<string, mixed> $cfg */
            $cfg = $reader($this->db, $connectionName);

            return $cfg;
        } catch (InvalidArgumentException) {
            // Fall through to connection's own config array for connectUsing()-only connections.
        }

        $fallback = $this->db->connection($connectionName)->getConfig();
        if (! is_array($fallback)) {
            return [];
        }
        /** @var array<string, mixed> $fallback */

        return $fallback;
    }

    /**
     * Captures the full normalized PostgreSQL 17 catalog snapshot for schema comparison.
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
            'database' => is_string($sessRow->db ?? null) ? $sessRow->db : '',
            'schema' => is_string($sessRow->schema_name ?? null) ? $sessRow->schema_name : $schema,
            'role' => is_string($sessRow->role_name ?? null) ? $sessRow->role_name : '',
            'pid' => is_numeric($sessRow->pid ?? null) ? (int) $sessRow->pid : 0,
            'server_version_num' => is_scalar($sessRow->server_version_num ?? null) ? (string) $sessRow->server_version_num : '',
            'block_size' => is_scalar($sessRow->block_size ?? null) ? (string) $sessRow->block_size : '',
            'in_recovery' => (bool) ($sessRow->in_recovery ?? false),
            'transaction_isolation' => is_string($sessRow->transaction_isolation ?? null) ? $sessRow->transaction_isolation : '',
        ];

        $relations = [];
        foreach ($db->select(
            'SELECT n.nspname, c.relname, c.relkind::text AS relkind, pg_get_userbyid(c.relowner) AS role_name,
                    c.relpersistence::text AS relpersistence, c.relrowsecurity, c.relforcerowsecurity,
                    COALESCE(ARRAY(SELECT x::text FROM unnest(c.relacl) AS x ORDER BY 1), ARRAY[]::text[]) AS acl_sorted
               FROM pg_catalog.pg_class c
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ?
              ORDER BY n.nspname, c.relkind, c.relname',
            [$schema],
            false,
        ) as $row) {
            assert($row instanceof stdClass);
            if ($row->relkind === 'i' || $row->relkind === 'I') {
                continue;
            }
            $relations[self::str($row->relname ?? null)] = [
                'nspname' => self::str($row->nspname ?? null),
                'relkind' => self::str($row->relkind ?? null),
                'role_name' => self::str($row->role_name ?? null),
                'relpersistence' => self::str($row->relpersistence ?? null),
                'relrowsecurity' => (bool) ($row->relrowsecurity ?? false),
                'relforcerowsecurity' => (bool) ($row->relforcerowsecurity ?? false),
                'relacl' => self::str($row->acl_sorted ?? '{}'),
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
            assert($row instanceof stdClass);
            $columns[self::str($row->relname ?? null)][] = [
                'attname' => self::str($row->attname ?? null),
                'data_type' => self::str($row->data_type ?? null),
                'attnotnull' => (bool) ($row->attnotnull ?? false),
                'attidentity' => self::str($row->attidentity ?? ''),
                'attgenerated' => self::str($row->attgenerated ?? ''),
                'collname' => self::nullableStr($row->collname ?? null),
                'default_expression' => self::nullableStr($row->default_expression ?? null),
            ];
        }
        ksort($columns, SORT_STRING);

        $constraints = [];
        foreach ($db->select(
            'SELECT c.relname, k.conname, k.contype::text AS contype, k.convalidated, k.condeferrable, k.condeferred,
                    pg_get_constraintdef(k.oid, false) AS definition
               FROM pg_catalog.pg_constraint k
               JOIN pg_catalog.pg_class c ON c.oid = k.conrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ?
              ORDER BY c.relname, k.conname',
            [$schema],
            false,
        ) as $row) {
            assert($row instanceof stdClass);
            $constraints[self::str($row->relname ?? null)][self::str($row->conname ?? null)] = [
                'contype' => self::str($row->contype ?? null),
                'convalidated' => (bool) ($row->convalidated ?? false),
                'condeferrable' => (bool) ($row->condeferrable ?? false),
                'condeferred' => (bool) ($row->condeferred ?? false),
                'definition' => self::str($row->definition ?? null),
            ];
        }
        ksort($constraints, SORT_STRING);

        $indexes = [];
        foreach ($db->select(
            'SELECT c.relname, i.relname AS index_name,
                    x.indisprimary, x.indisunique, x.indnullsnotdistinct, x.indisready, x.indisvalid,
                    pg_get_indexdef(i.oid) AS definition, pg_get_expr(x.indpred, x.indrelid) AS predicate
               FROM pg_catalog.pg_index x
               JOIN pg_catalog.pg_class c ON c.oid = x.indrelid
               JOIN pg_catalog.pg_class i ON i.oid = x.indexrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ?
              ORDER BY c.relname, i.relname',
            [$schema],
            false,
        ) as $row) {
            assert($row instanceof stdClass);
            $indexes[self::str($row->relname ?? null)][self::str($row->index_name ?? null)] = [
                'indisprimary' => (bool) ($row->indisprimary ?? false),
                'indisunique' => (bool) ($row->indisunique ?? false),
                'indnullsnotdistinct' => (bool) ($row->indnullsnotdistinct ?? false),
                'indisready' => (bool) ($row->indisready ?? false),
                'indisvalid' => (bool) ($row->indisvalid ?? false),
                'definition' => self::str($row->definition ?? null),
                'predicate' => self::nullableStr($row->predicate ?? null),
            ];
        }
        ksort($indexes, SORT_STRING);

        $triggers = [];
        foreach ($db->select(
            'SELECT c.relname, t.tgname, t.tgenabled::text AS tgenabled, pg_get_triggerdef(t.oid, false) AS definition
               FROM pg_catalog.pg_trigger t
               JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ? AND NOT t.tgisinternal
              ORDER BY c.relname, t.tgname',
            [$schema],
            false,
        ) as $row) {
            assert($row instanceof stdClass);
            $triggers[self::str($row->relname ?? null)][self::str($row->tgname ?? null)] = [
                'tgenabled' => self::str($row->tgenabled ?? null),
                'definition' => self::str($row->definition ?? null),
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
            assert($row instanceof stdClass);
            $sig = self::str($row->proname ?? null).'('.self::str($row->arguments ?? null).')';
            $functions[$sig] = [
                'role_name' => self::str($row->role_name ?? null),
                'prosecdef' => (bool) ($row->prosecdef ?? false),
                'proconfig' => self::nullableStr($row->proconfig ?? null),
                'bodySha256' => hash('sha256', self::str($row->definition ?? null)),
            ];
        }
        ksort($functions, SORT_STRING);

        $quotedSchema = '"'.str_replace('"', '""', $schema).'"';

        $hasJournalTable = isset($relations['migrations']);
        $journal = [];
        $journalDuplicates = [];
        if ($hasJournalTable) {
            foreach ($db->select("SELECT migration, batch FROM {$quotedSchema}.\"migrations\" ORDER BY batch, id", [], false) as $row) {
                assert($row instanceof stdClass);
                $journal[] = ['migration' => self::str($row->migration ?? null), 'batch' => self::intVal($row->batch ?? null)];
            }
            foreach ($db->select("SELECT migration FROM {$quotedSchema}.\"migrations\" GROUP BY migration HAVING count(*) <> 1 ORDER BY migration", [], false) as $row) {
                assert($row instanceof stdClass);
                $journalDuplicates[] = self::str($row->migration ?? null);
            }
        }

        $moduleRecords = [];
        $hasModuleRecordsTable = false;
        foreach (ModuleJournal::cases() as $journalScope) {
            $table = $journalScope->table();
            if (! isset($relations[$table])) {
                continue;
            }

            $hasModuleRecordsTable = true;
            foreach ($db->select(
                "SELECT module_name, record_type, reference
                   FROM {$quotedSchema}.\"{$table}\"
                  WHERE record_type IN ('table','column','index')",
                [],
                false,
            ) as $row) {
                assert($row instanceof stdClass);
                $moduleRecords[] = new ModuleOwnership(
                    $journalScope,
                    self::str($row->module_name ?? null),
                    self::str($row->record_type ?? null),
                    self::str($row->reference ?? null),
                );
            }
        }
        // Canonical PHP sorting keeps the digest independent of database collation.
        usort($moduleRecords, ModuleOwnership::compare(...));

        $normalized = [
            'relations' => $relations,
            'columns' => $columns,
            'constraints' => $constraints,
            'indexes' => $indexes,
            'triggers' => $triggers,
            'functions' => $functions,
            'moduleRecords' => ModuleOwnership::rows($moduleRecords),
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

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function nullableStr(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    private static function intVal(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
