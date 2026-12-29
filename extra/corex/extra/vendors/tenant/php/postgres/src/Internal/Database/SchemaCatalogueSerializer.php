<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;

use function array_map;
use function array_values;
use function hash;

/**
 * Stable, read-only projection of the supported PostgreSQL schema surface.
 *
 * Physical database identity, ACLs, OIDs, table statistics and sequence
 * current values deliberately never enter the projection.
 *
 * @internal
 */
#[Internal]
final class SchemaCatalogueSerializer
{
    /** @return array<string, mixed> */
    public function catalogue(Connection $connection): array
    {
        $relations = $connection->select(<<<'SQL'
            SELECT n.nspname AS schema_name, c.relname AS table_name,
                   c.relpersistence AS persistence, c.relreplident AS replica_identity
            FROM pg_catalog.pg_class c
            INNER JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind = 'r'
              AND c.relpersistence <> 't'
              AND n.nspname NOT IN ('pg_catalog', 'information_schema')
              AND n.nspname NOT LIKE 'pg_toast%'
              AND n.nspname NOT LIKE 'pg_temp%'
              AND n.nspname NOT LIKE 'pg_toast_temp%'
            ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"
            SQL);

        $schemas = [];
        if ($relations !== []) {
            $columnsByTable = $this->columnsByTable($connection);
            $constraintsByTable = $this->constraintsByTable($connection);
            $indexesByTable = $this->indexesByTable($connection);

            foreach ($relations as $relation) {
                $relation = DatabaseValue::row($relation);
                $schema = DatabaseValue::text($relation->schema_name);
                $table = DatabaseValue::text($relation->table_name);
                $schemas[$schema]['name'] = $schema;
                $schemas[$schema]['tables'][] = [
                    'name' => $table,
                    'persistence' => DatabaseValue::text($relation->persistence),
                    'replica_identity' => DatabaseValue::text($relation->replica_identity),
                    'columns' => $columnsByTable[$schema][$table] ?? [],
                    'constraints' => $constraintsByTable[$schema][$table] ?? [],
                    'indexes' => $indexesByTable[$schema][$table] ?? [],
                ];
            }
        }

        $extensions = array_map(static function (mixed $row): array {
            $extension = DatabaseValue::row($row);

            return [
                'name' => DatabaseValue::text($extension->name),
                'schema' => DatabaseValue::text($extension->schema_name),
                'version' => DatabaseValue::text($extension->version),
            ];
        }, $connection->select(<<<'SQL'
            SELECT e.extname AS name, n.nspname AS schema_name, e.extversion AS version
            FROM pg_catalog.pg_extension e
            INNER JOIN pg_catalog.pg_namespace n ON n.oid = e.extnamespace
            ORDER BY e.extname COLLATE "C"
            SQL));

        return [
            'format_version' => 1,
            'extensions' => $extensions,
            'schemas' => array_values($schemas),
        ];
    }

    public function hash(Connection $connection): string
    {
        return hash('sha256', $this->encode($this->catalogue($connection)));
    }

    /** @param array<string, mixed> $catalogue */
    public function encode(array $catalogue): string
    {
        return CanonicalIntent::encode($catalogue);
    }

    /** @return array<string, array<string, list<array<string, mixed>>>> */
    private function columnsByTable(Connection $connection): array
    {
        $rows = $connection->select(<<<'SQL'
            SELECT n.nspname AS schema_name, c.relname AS table_name,
                   a.attname AS name, a.attnum AS ordinal, pg_catalog.format_type(a.atttypid, a.atttypmod) AS type_name,
                   NOT a.attnotnull AS nullable, pg_catalog.pg_get_expr(d.adbin, d.adrelid, false) AS default_expression,
                   a.attidentity AS identity_kind, a.attgenerated AS generated_kind,
                   CASE WHEN coll.oid IS NULL THEN NULL ELSE coll.collnamespace::pg_catalog.regnamespace::text || '.' || coll.collname END AS collation_name
            FROM pg_catalog.pg_attribute a
            INNER JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
            INNER JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_catalog.pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
            LEFT JOIN pg_catalog.pg_collation coll ON coll.oid = a.attcollation AND a.attcollation <> 0
            WHERE c.relkind = 'r'
              AND c.relpersistence <> 't'
              AND n.nspname NOT IN ('pg_catalog', 'information_schema')
              AND n.nspname NOT LIKE 'pg_toast%'
              AND n.nspname NOT LIKE 'pg_temp%'
              AND n.nspname NOT LIKE 'pg_toast_temp%'
              AND a.attnum > 0
              AND NOT a.attisdropped
            ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C", a.attnum
            SQL);

        $grouped = [];
        foreach ($rows as $row) {
            $column = DatabaseValue::row($row);
            $schema = DatabaseValue::text($column->schema_name);
            $table = DatabaseValue::text($column->table_name);
            $grouped[$schema][$table][] = [
                'name' => DatabaseValue::text($column->name),
                'ordinal' => DatabaseValue::decimal($column->ordinal),
                'type' => DatabaseValue::text($column->type_name),
                'nullable' => (bool) $column->nullable,
                'default' => $column->default_expression,
                'identity' => DatabaseValue::text($column->identity_kind),
                'generated' => DatabaseValue::text($column->generated_kind),
                'collation' => $column->collation_name,
            ];
        }

        return $grouped;
    }

    /** @return array<string, array<string, list<array<string, mixed>>>> */
    private function constraintsByTable(Connection $connection): array
    {
        $rows = $connection->select(<<<'SQL'
            SELECT n.nspname AS schema_name, c.relname AS table_name,
                   con.conname AS name, con.contype AS type, pg_catalog.pg_get_constraintdef(con.oid, false) AS definition,
                   con.convalidated AS validated, con.condeferrable AS deferrable, con.condeferred AS initially_deferred
            FROM pg_catalog.pg_constraint con
            INNER JOIN pg_catalog.pg_class c ON c.oid = con.conrelid
            INNER JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind = 'r'
              AND c.relpersistence <> 't'
              AND n.nspname NOT IN ('pg_catalog', 'information_schema')
              AND n.nspname NOT LIKE 'pg_toast%'
              AND n.nspname NOT LIKE 'pg_temp%'
              AND n.nspname NOT LIKE 'pg_toast_temp%'
            ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C", con.conname COLLATE "C"
            SQL);

        $grouped = [];
        foreach ($rows as $row) {
            $constraint = DatabaseValue::row($row);
            $schema = DatabaseValue::text($constraint->schema_name);
            $table = DatabaseValue::text($constraint->table_name);
            $grouped[$schema][$table][] = [
                'name' => DatabaseValue::text($constraint->name),
                'type' => DatabaseValue::text($constraint->type),
                'definition' => DatabaseValue::text($constraint->definition),
                'validated' => (bool) $constraint->validated,
                'deferrable' => (bool) $constraint->deferrable,
                'initially_deferred' => (bool) $constraint->initially_deferred,
            ];
        }

        return $grouped;
    }

    /** @return array<string, array<string, list<array<string, mixed>>>> */
    private function indexesByTable(Connection $connection): array
    {
        $rows = $connection->select(<<<'SQL'
            SELECT n.nspname AS schema_name, c.relname AS table_name,
                   i.relname AS name, pg_catalog.pg_get_indexdef(i.oid, 0, false) AS definition,
                   idx.indisvalid AS valid, idx.indisready AS ready
            FROM pg_catalog.pg_index idx
            INNER JOIN pg_catalog.pg_class c ON c.oid = idx.indrelid
            INNER JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            INNER JOIN pg_catalog.pg_class i ON i.oid = idx.indexrelid
            WHERE c.relkind = 'r'
              AND c.relpersistence <> 't'
              AND n.nspname NOT IN ('pg_catalog', 'information_schema')
              AND n.nspname NOT LIKE 'pg_toast%'
              AND n.nspname NOT LIKE 'pg_temp%'
              AND n.nspname NOT LIKE 'pg_toast_temp%'
            ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C", i.relname COLLATE "C"
            SQL);

        $grouped = [];
        foreach ($rows as $row) {
            $index = DatabaseValue::row($row);
            $schema = DatabaseValue::text($index->schema_name);
            $table = DatabaseValue::text($index->table_name);
            $grouped[$schema][$table][] = [
                'name' => DatabaseValue::text($index->name),
                'definition' => DatabaseValue::text($index->definition),
                'valid' => (bool) $index->valid,
                'ready' => (bool) $index->ready,
            ];
        }

        return $grouped;
    }
}
