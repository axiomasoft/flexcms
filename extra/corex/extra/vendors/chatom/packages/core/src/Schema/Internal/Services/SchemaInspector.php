<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\SchemaObject;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;

/**
 * Reads the actual schema of the expected tables through Laravel's schema inspection, plus named CHECK constraints
 * and triggers (PostgreSQL, MySQL) and expected functions (PostgreSQL). Read-only.
 *
 * @phpstan-type Column array{name: string, type: string, nullable: bool, auto_increment?: bool, collation?: string|null, collation_identity?: string|null, generation?: array{type: string, expression: string|null, definition_verified?: bool}|null, ...<string, mixed>}
 * @phpstan-type Index array{name: string, columns: list<string>, unique: bool, primary: bool, algorithm?: string|null, definition_verified?: bool, ...<string, mixed>}
 * @phpstan-type ForeignKey array{name: string|null, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete?: string|null, on_update?: string|null, definition_verified?: bool, ...<string, mixed>}
 * @phpstan-type ActualTable array{columns: list<Column>, indexes: list<Index>, foreign_keys: list<ForeignKey>, objects: array<string, array{kind: string, definition: string, enforced?: bool, modifiers_verified?: bool, catalog?: array<string, mixed>|null, schema?: string}>}
 */
#[Internal]
final class SchemaInspector
{
    /** @return list<string> database table names of the connection's current schema */
    public function tables(Connection $connection): array
    {
        // Without a schema, MySQL lists the tables of every database on the server, not only the connection's own.
        $schema = $connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : null;
        $tables = $connection->getSchemaBuilder()->getTableListing($schema, schemaQualified: false);
        sort($tables);

        return $tables;
    }

    /**
     * @param  list<string>  $tables  database table names to read (those that exist)
     * @return array<string, ActualTable>
     */
    public function actual(Connection $connection, array $tables, ExpectedSchema $expected): array
    {
        $schema = $connection->getSchemaBuilder();
        $prefix = $connection->getTablePrefix();
        $actual = [];

        foreach ($tables as $table) {
            $local = substr($table, strlen($prefix));
            $columns = $schema->getColumns($local);

            if ($connection->getDriverName() === 'pgsql') {
                $collations = $this->rows($connection,
                    'select a.attname as name, cn.nspname || chr(46) || co.collname as identity from pg_attribute a join pg_class t on t.oid = a.attrelid join pg_namespace n on n.oid = t.relnamespace join pg_collation co on co.oid = a.attcollation join pg_namespace cn on cn.oid = co.collnamespace where t.relname = ? and n.nspname = current_schema() and a.attnum > 0 and not a.attisdropped', [$table],
                );
                $collations = array_column($collations, 'identity', 'name');
                foreach ($columns as &$column) {
                    $identity = $collations[$column['name']] ?? null;
                    $column['collation_identity'] = $identity === null ? null : Values::string($identity);

                    if ($column['generation'] !== null) {
                        $builtins = $this->row($connection, "select to_regprocedure('to_tsvector(regconfig,text)') = 'pg_catalog.to_tsvector(regconfig,text)'::regprocedure and 'simple'::regconfig = 'pg_catalog.simple'::regconfig as verified");
                        $column['generation']['definition_verified'] = $this->catalogVersionSupported($connection) && $this->catalogBoolean($builtins['verified']);
                    }
                }
                unset($column);
            } elseif ($connection->getDriverName() === 'mysql') {
                foreach ($columns as &$column) {
                    if ($column['generation'] !== null) {
                        // information_schema escapes the quotes of string literals (`_utf8mb4\':\'`); MySQL functions are
                        // built in and cannot be shadowed, so the server family alone bounds the proof.
                        $column['generation']['expression'] = is_string($column['generation']['expression'])
                            ? str_replace("\\'", "'", $column['generation']['expression']) : null;
                        $column['generation']['definition_verified'] = $this->catalogVersionSupported($connection);
                    }
                }
                unset($column);
            }
            $actual[$table] = [
                'columns' => $columns,
                'indexes' => $this->indexes($connection, $table, $schema->getIndexes($local)),
                'foreign_keys' => $this->foreignKeys($connection, $table, $schema->getForeignKeys($local)),
                'objects' => $this->objects($connection, $table, $expected->tables[$table]['objects'] ?? []),
            ];
        }

        return $actual;
    }

    private function catalogVersionSupported(Connection $connection): bool
    {
        // Positive catalog proof is bounded to the server families actually covered by this design.
        // New versions remain valid execution matrix targets but unverified until their catalog proof is tested.
        $version = $connection->getServerVersion();

        return ($connection->getDriverName() === 'pgsql' && (str_starts_with($version, '16.') || str_starts_with($version, '17.') || str_starts_with($version, '18.')))
            || ($connection->getDriverName() === 'mysql' && (str_starts_with($version, '8.4.') || str_starts_with($version, '9.7.')));
    }

    /**
     * Ordinary PK/UNIQUE/btree and the V1 tsvector GIN index, including catalog modifier proof.
     *
     * @param  list<Index>  $indexes
     * @return list<Index>
     */
    private function indexes(Connection $connection, string $table, array $indexes): array
    {
        $proof = [];

        if ($connection->getDriverName() === 'pgsql') {
            $rows = $this->rows($connection, "select ic.relname as name, am.amname as algorithm, (am.amname in ('btree', 'gin') and ic.reloptions is null and i.indisvalid and i.indisready and i.indislive and i.indimmediate and i.indpred is null and i.indexprs is null and i.indnkeyatts = i.indnatts and not i.indnullsnotdistinct and not exists (select 1 from unnest(i.indoption) o where o <> 0) and not exists (select 1 from unnest(i.indclass) oc join pg_opclass op on op.oid = oc where not op.opcdefault) and not exists (select 1 from unnest(i.indkey, i.indcollation) k(attnum, coll) join pg_attribute a on a.attrelid = t.oid and a.attnum = k.attnum where a.attcollation <> k.coll) and not exists (select 1 from pg_constraint c where c.conindid = i.indexrelid and c.contype in ('p','u','x') and (c.contype = 'x' or c.condeferrable or c.condeferred or not c.convalidated or not c.conislocal or c.coninhcount <> 0))) as verified from pg_index i join pg_class ic on ic.oid = i.indexrelid join pg_class t on t.oid = i.indrelid join pg_namespace n on n.oid = t.relnamespace join pg_am am on am.oid = ic.relam where t.relname = ? and n.nspname = current_schema()", [$table]);
            foreach ($rows as $row) {
                $proof[strtolower(Values::string($row['name']))] = ['verified' => $this->catalogBoolean($row['verified']), 'algorithm' => Values::string($row['algorithm'])];
            }
        } elseif ($connection->getDriverName() === 'mysql') {
            $rows = $this->rows($connection, "select index_name as name, min(index_type = 'BTREE' and sub_part is null and expression is null and collation = 'A' and is_visible = 'YES') as verified from information_schema.statistics where table_schema = database() and table_name = ? group by index_name", [$table]);
            foreach ($rows as $row) {
                $proof[strtolower(Values::string($row['name']))] = ['verified' => $this->catalogBoolean($row['verified']), 'algorithm' => 'btree'];
            }
        }
        $enriched = [];
        foreach ($indexes as $index) {
            $metadata = $proof[strtolower($index['name'])] ?? [];
            $enriched[] = [...$index,
                'definition_verified' => $this->catalogVersionSupported($connection) && ($metadata['verified'] ?? false),
                'algorithm' => $metadata['algorithm'] ?? null,
            ];
        }

        return $enriched;
    }

    /**
     * Catalog proof for ordinary validated, nondeferrable, MATCH SIMPLE FK only.
     *
     * @param  list<ForeignKey>  $keys
     * @return list<ForeignKey>
     */
    private function foreignKeys(Connection $connection, string $table, array $keys): array
    {
        $driver = $connection->getDriverName();
        $metadata = [];

        if ($driver === 'pgsql') {
            $rows = $this->rows($connection, "select c.conname as name, c.confmatchtype as match_type, c.condeferrable as deferrable, c.condeferred as deferred, c.convalidated as validated, coalesce((to_jsonb(c)->>'conenforced')::boolean, current_setting('server_version_num')::int < 180000) as enforced, c.conislocal as is_local, c.coninhcount as inherited, c.confdelsetcols as delete_columns, rn.nspname as target_schema from pg_constraint c join pg_class t on t.oid = c.conrelid join pg_namespace n on n.oid = t.relnamespace join pg_class rt on rt.oid = c.confrelid join pg_namespace rn on rn.oid = rt.relnamespace where c.contype = 'f' and t.relname = ? and n.nspname = current_schema()", [$table]);
            $schema = Values::string($this->row($connection, 'select current_schema() as name')['name']);
            foreach ($rows as $row) {
                $metadata[Values::string($row['name'])] = $row['match_type'] === 's' && ! $this->catalogBoolean($row['deferrable']) && ! $this->catalogBoolean($row['deferred'])
                    && $this->catalogBoolean($row['validated']) && $this->catalogBoolean($row['enforced']) && $this->catalogBoolean($row['is_local']) && Values::integer($row['inherited']) === 0
                    && $row['delete_columns'] === null && $row['target_schema'] === $schema;
            }
        } elseif ($driver === 'mysql') {
            $rows = $this->rows($connection, 'select r.constraint_name as name, r.match_option as match_mode, r.unique_constraint_schema as target_schema, t.engine as storage_engine from information_schema.referential_constraints r join information_schema.tables t on t.table_schema = r.constraint_schema and t.table_name = r.table_name where r.constraint_schema = database() and r.table_name = ?', [$table]);
            foreach ($rows as $row) {
                $metadata[Values::string($row['name'])] = strtoupper(Values::string($row['match_mode'])) === 'NONE' && strtoupper(Values::string($row['storage_engine'])) === 'INNODB'
                    && $row['target_schema'] === $connection->getDatabaseName();
            }
        }
        foreach ($keys as &$key) {
            // SQLite's pragma omits deferrability. Unsupported/missing catalog proof fails closed.
            $key['definition_verified'] = $this->catalogVersionSupported($connection) && ($metadata[$key['name'] ?? ''] ?? false);
        }
        unset($key);

        return $keys;
    }

    /**
     * @param  array<string, array{kind: string, definition: string}>  $expectedObjects
     * @return array<string, array{kind: string, definition: string, enforced?: bool, modifiers_verified?: bool, catalog?: array<string, mixed>|null, schema?: string}>
     */
    private function objects(Connection $connection, string $table, array $expectedObjects): array
    {
        $objects = [];
        switch ($connection->getDriverName()) {
            case 'pgsql':
                $checks = $this->rows($connection,
                    "select c.conname as name, pg_get_expr(c.conbin, c.conrelid) as definition, (c.convalidated and coalesce((to_jsonb(c)->>'conenforced')::boolean, current_setting('server_version_num')::int < 180000)) as enforced, c.connoinherit as no_inherit, c.conislocal as is_local, c.coninhcount as inherited from pg_constraint c join pg_class t on t.oid = c.conrelid join pg_namespace n on n.oid = t.relnamespace where c.contype = 'c' and t.relname = ? and n.nspname = current_schema()",
                    [$table],
                );
                foreach ($checks as $row) {
                    $objects[Values::string($row['name'])] = ['kind' => SchemaObject::CHECK, 'definition' => Values::string($row['definition']), 'enforced' => $this->catalogBoolean($row['enforced']), 'modifiers_verified' => $this->catalogVersionSupported($connection) && ! $this->catalogBoolean($row['no_inherit']) && $this->catalogBoolean($row['is_local']) && Values::integer($row['inherited']) === 0];
                }
                $triggers = $this->rows($connection,
                    "select g.tgname as name, pg_get_triggerdef(g.oid) as definition, n.nspname as schema, (g.tgenabled = 'O' and g.tgconstraint = 0 and not g.tgdeferrable and not g.tginitdeferred and g.tgnargs = 0 and g.tgqual is null and g.tgoldtable is null and g.tgnewtable is null and pn.nspname = n.nspname) as verified from pg_trigger g join pg_class t on t.oid = g.tgrelid join pg_namespace n on n.oid = t.relnamespace join pg_proc p on p.oid = g.tgfoid join pg_namespace pn on pn.oid = p.pronamespace where not g.tgisinternal and t.relname = ? and n.nspname = current_schema()", [$table],
                );
                foreach ($triggers as $row) {
                    $objects[Values::string($row['name'])] = ['kind' => SchemaObject::TRIGGER, 'definition' => Values::string($row['definition']), 'modifiers_verified' => $this->catalogVersionSupported($connection) && $this->catalogBoolean($row['verified']), 'catalog' => CatalogObjectDefinition::trigger(Values::string($row['definition']), Values::string($row['schema'])), 'schema' => Values::string($row['schema'])];
                }
                foreach ($expectedObjects as $name => $object) {
                    if ($object['kind'] !== SchemaObject::FUNCTION) {
                        continue;
                    }
                    $rows = $this->rows($connection, "select pg_get_functiondef(p.oid) as definition, p.prosrc as body, (l.lanname = 'plpgsql' and p.prokind = 'f' and p.pronargs = 0 and p.proallargtypes is null and p.proargnames is null and p.provariadic = 0 and p.pronargdefaults = 0 and p.prorettype = 'pg_catalog.trigger'::regtype and not p.proretset and p.provolatile = 'v' and not p.proisstrict and not p.prosecdef and not p.proleakproof and p.proparallel = 'u' and p.proconfig is null and p.prosupport = 0 and p.procost = 100 and p.prorows = 0 and p.probin is null) as verified from pg_proc p join pg_namespace n on n.oid = p.pronamespace join pg_language l on l.oid = p.prolang where p.proname = ? and n.nspname = current_schema()", [$name]);

                    if ($rows !== []) {
                        $body = count($rows) === 1 ? SqlTokens::read(Values::string($rows[0]['body'])) : null;
                        $objects[$name] = ['kind' => SchemaObject::FUNCTION, 'definition' => implode("\n", Values::strings(array_column($rows, 'definition'))), 'modifiers_verified' => $this->catalogVersionSupported($connection) && count($rows) === 1 && $this->catalogBoolean($rows[0]['verified']), 'catalog' => $body === null ? null : ['name' => $name, 'body' => $body]];
                    }
                }

                break;
            case 'mysql':
                $checks = $this->rows($connection,
                    "select t.constraint_name as name, c.check_clause as definition, t.enforced from information_schema.table_constraints t join information_schema.check_constraints c on c.constraint_schema = t.constraint_schema and c.constraint_name = t.constraint_name where t.table_schema = database() and t.table_name = ? and t.constraint_type = 'CHECK'", [$table],
                );
                // CHECK_CLAUSE escapes quote delimiters. SHOW CREATE provides SQL without that catalog encoding.
                $definitions = [];

                if ($checks !== []) {
                    $ddl = $this->row($connection, 'show create table '.$connection->getSchemaGrammar()->wrap($table));
                    preg_match_all('/^\s*CONSTRAINT `([a-z_][a-z0-9_]*)` CHECK \((.*)\)(?: \/\*![0-9]+ NOT ENFORCED \*\/)?[,]?\s*$/m', Values::string($ddl['Create Table'] ?? ''), $matches, PREG_SET_ORDER);
                    foreach ($matches as $match) {
                        $definitions[$match[1]] = $match[2];
                    }
                }
                foreach ($checks as $row) {
                    $objects[Values::string($row['name'])] = ['kind' => SchemaObject::CHECK, 'definition' => $definitions[Values::string($row['name'])] ?? Values::string($row['definition']), 'enforced' => strtoupper(Values::string($row['enforced'] ?? $row['ENFORCED'])) === 'YES', 'modifiers_verified' => $this->catalogVersionSupported($connection)];
                }
                $triggers = $this->rows($connection, 'select trigger_name as name, action_timing as timing, event_manipulation as event, event_object_table as tbl, action_statement as definition from information_schema.triggers where event_object_schema = database() and event_object_table = ?', [$table]);
                foreach ($triggers as $row) {
                    $objects[Values::string($row['name'])] = ['kind' => SchemaObject::TRIGGER, 'definition' => Values::string($row['definition']), 'modifiers_verified' => $this->catalogVersionSupported($connection), 'catalog' => CatalogObjectDefinition::mysqlTrigger(Values::string($row['name']), Values::string($row['timing']), Values::string($row['event']), Values::string($row['tbl']), Values::string($row['definition']))];
                }

                break;
        }

        ksort($objects);

        return $objects;
    }

    private function catalogBoolean(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    /** @param array<array-key, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    private function rows(Connection $connection, string $sql, array $bindings = []): array
    {
        $rows = [];
        foreach ($connection->select($sql, $bindings) as $row) {
            $rows[] = Values::record((array) $row);
        }

        return $rows;
    }

    /** @param array<array-key, mixed> $bindings
     * @return array<string, mixed>
     */
    private function row(Connection $connection, string $sql, array $bindings = []): array
    {
        return Values::record((array) $connection->selectOne($sql, $bindings));
    }
}
