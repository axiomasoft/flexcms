<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\SchemaFinding;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * Expected (recorded steps) vs actual (introspection) for one space. Pure; the input `actual` is what SchemaInspector
 * collected. Compares tables, columns (full type via ColumnShape, nullability, collation), primary key, indexes and uniques by name,
 * foreign keys by name (by columns + referenced table on SQLite, which reports no FK names), and object definitions. Unsupported equivalence is a finding and always refuses repair.
 * Default values are not compared here (driver-specific rendering); fresh≡upgraded dumps cover them.
 *
 * @phpstan-import-type Table from ExpectedSchema
 * @phpstan-import-type ActualTable from SchemaInspector
 * @phpstan-import-type ForeignKey from SchemaInspector
 */
#[Internal]
final class SchemaComparator
{
    /**
     * @param  array<string, ActualTable>  $actual  by database table name
     * @param  list<string>  $candidates  existing tables that belong to this space by name but are not expected
     * @return list<SchemaFinding>
     */
    public function compare(ExpectedSchema $expected, array $actual, string $driver, array $candidates = []): array
    {
        $findings = [];

        foreach ($expected->tables as $table => $want) {
            if (! isset($actual[$table])) {
                $findings[] = new SchemaFinding($table, 'missing-table', '*');

                continue;
            }

            $findings = [...$findings, ...$this->table($table, $want, $actual[$table], $driver)];
        }

        foreach ($candidates as $table) {
            if (! isset($expected->tables[$table])) {
                $findings[] = new SchemaFinding($table, 'unexpected-table', '*');
            }
        }

        usort($findings, static fn (SchemaFinding $a, SchemaFinding $b): int => strcmp($a->line(), $b->line()));

        return $findings;
    }

    /**
     * @param  Table  $want
     * @param  ActualTable  $have
     * @return list<SchemaFinding>
     */
    private function table(string $table, array $want, array $have, string $driver): array
    {
        $findings = [];
        $columns = [];

        foreach ($have['columns'] as $column) {
            $columns[$column['name']] = $column;
        }

        foreach ($want['columns'] as $name => $column) {
            if (! isset($columns[$name])) {
                $findings[] = new SchemaFinding($table, 'missing-column', $name);

                continue;
            }

            $type = ColumnShape::expected($driver, $column);
            $actualType = ColumnShape::actual($driver, $columns[$name]);

            $attributes = $column;

            $digest = $driver === 'mysql' && $column['type'] === 'binary' && isset($column['storedAs']);

            if (($driver === 'pgsql' && $column['type'] === 'tsvector' && isset($column['storedAs'])) || $digest) {
                unset($attributes['storedAs'], $attributes['fixed']);
            }

            if ($type === null || $actualType === null || ColumnShape::unsupported($attributes) !== []) {
                $findings[] = new SchemaFinding($table, 'column-definition-unverified', $name);
            } elseif ($type !== $actualType) {
                $findings[] = new SchemaFinding($table, 'column-type', $name, $type, $actualType);
            }

            if (($column['autoIncrement'] ?? false) !== ($columns[$name]['auto_increment'] ?? false)) {
                $findings[] = new SchemaFinding($table, 'column-auto-increment', $name);
            }

            $generation = $columns[$name]['generation'] ?? null;

            if (($column['storedAs'] ?? null) !== null || $generation !== null) {
                $wantedExpression = (($driver === 'pgsql' && $column['type'] === 'tsvector') || $digest) && is_string($column['storedAs'] ?? null)
                    ? SchemaExpression::normalize($column['storedAs'], $want['columns'], generated: true) : null;
                $observedExpression = is_string($generation['expression'] ?? null)
                    ? SchemaExpression::normalize($generation['expression'], $want['columns'], generated: true) : null;

                if ($wantedExpression === null || $observedExpression === null || ($generation['type'] ?? null) !== 'stored' || ($generation['definition_verified'] ?? false) !== true) {
                    $findings[] = new SchemaFinding($table, 'column-definition-unverified', $name);
                } elseif ($wantedExpression !== $observedExpression) {
                    $findings[] = new SchemaFinding($table, 'column-generation', $name, $wantedExpression, $observedExpression);
                }
            }

            if (array_key_exists('effectiveCollation', $column) && $driver !== 'sqlite') {
                $collation = $columns[$name][$driver === 'pgsql' ? 'collation_identity' : 'collation'] ?? null;

                if ($column['effectiveCollation'] === null || $collation === null) {
                    $findings[] = new SchemaFinding($table, 'column-definition-unverified', $name);
                } elseif ($column['effectiveCollation'] !== $collation) {
                    $findings[] = new SchemaFinding($table, 'column-collation', $name, Values::string($column['effectiveCollation']), $collation);
                }
            }

            if ($column['nullable'] !== $columns[$name]['nullable']) {
                $findings[] = new SchemaFinding($table, 'column-nullable', $name, $column['nullable'] ? 'null' : 'not null', $columns[$name]['nullable'] ? 'null' : 'not null');
            }
        }

        foreach (array_diff_key($columns, $want['columns']) as $name => $unused) {
            $findings[] = new SchemaFinding($table, 'unexpected-column', $name);
        }

        $primary = [];
        $indexes = [];

        if ($want['primary'] !== [] && ! isset($want['primary_definition'])) {
            $findings[] = new SchemaFinding($table, 'index-definition-unverified', '(primary)');
        }

        foreach ($want['index_definitions'] ?? [] as $name => $definition) {
            $unknown = array_diff(array_keys($definition), ['name', 'index', 'columns', 'algorithm', 'operatorClass']);
            $algorithms = $driver === 'pgsql' && ($definition['name'] ?? null) === 'index' ? [null, 'btree', 'gin'] : [null, 'btree'];

            if ($unknown !== [] || ($definition['operatorClass'] ?? null) !== null || ! in_array($definition['algorithm'] ?? null, $algorithms, true)) {
                $findings[] = new SchemaFinding($table, 'index-definition-unverified', $name);
            }
        }

        foreach ($have['indexes'] as $index) {
            if (($index['definition_verified'] ?? false) !== true || ! is_string($index['algorithm'] ?? null)) {
                $findings[] = new SchemaFinding($table, 'index-definition-unverified', $index['name']);
            }

            if ($index['primary'] === true) {
                $primary = $index['columns'];

                continue;
            }

            $indexes[$index['name']] = ['columns' => $index['columns'], 'unique' => $index['unique'], 'algorithm' => $index['algorithm'] ?? null];
        }

        if ($primary !== $want['primary']) {
            $findings[] = new SchemaFinding($table, 'primary-key', '*', implode(',', $want['primary']), implode(',', $primary));
        }

        foreach ($want['indexes'] as $name => $index) {
            $index['algorithm'] = Values::string($want['index_definitions'][$name]['algorithm'] ?? 'btree');

            if (! isset($want['index_definitions'][$name])) {
                $findings[] = new SchemaFinding($table, 'index-definition-unverified', $name);
            }

            if (! isset($indexes[$name])) {
                $findings[] = new SchemaFinding($table, 'missing-index', $name);
            } elseif ($indexes[$name]['columns'] !== $index['columns'] || $indexes[$name]['unique'] !== $index['unique']
                || ($indexes[$name]['algorithm'] !== null && $indexes[$name]['algorithm'] !== $index['algorithm'])) {
                $findings[] = new SchemaFinding($table, 'index-shape', $name, $this->index($index), $this->index($indexes[$name]));
            }
        }

        foreach (array_diff_key($indexes, $want['indexes']) as $name => $index) {
            $findings[] = new SchemaFinding($table, 'unexpected-index', $name, '', $this->index($index));
        }

        $findings = [...$findings, ...$this->foreignKeys($table, $want['foreign'], $have['foreign_keys'], $driver)];

        foreach ($want['objects'] as $name => $object) {
            $actual = $have['objects'][$name] ?? null;

            if ($actual === null || $actual['kind'] !== $object['kind']) {
                $findings[] = new SchemaFinding($table, 'missing-object', $name, $object['kind']);

                continue;
            }
            $definition = match ($object['kind']) {
                'check' => ObjectDefinition::check($object['definition'], $want['columns']),
                'function' => CatalogObjectDefinition::function($object['definition']),
                'trigger' => CatalogObjectDefinition::trigger($object['definition'], $actual['schema'] ?? ''),
                default => null,
            };
            $actualDefinition = $actual['kind'] === 'check' ? ObjectDefinition::check($actual['definition'], $want['columns']) : ($actual['catalog'] ?? null);

            if ($definition === null || $actualDefinition === null || ($actual['modifiers_verified'] ?? false) !== true) {
                $findings[] = new SchemaFinding($table, 'object-definition-unverified', $name, $object['definition'], $actual['definition']);
            } elseif ($definition !== $actualDefinition || ($object['kind'] === 'check' && ($actual['enforced'] ?? false) !== true)) {
                $findings[] = new SchemaFinding($table, 'object-definition', $name, $object['definition'], $actual['definition']);
            }
        }

        foreach (array_diff_key($have['objects'], $want['objects']) as $name => $object) {
            $findings[] = new SchemaFinding($table, 'unexpected-object', $name, '', $object['kind']);
        }

        return $findings;
    }

    /**
     * @param  array<string, array{columns: list<string>, on: string, references: list<string>, on_delete: string, on_update: string, definition?: array<string, mixed>}>  $want
     * @param  list<ForeignKey>  $have
     * @return list<SchemaFinding>
     */
    private function foreignKeys(string $table, array $want, array $have, string $driver): array
    {
        $findings = [];
        $actual = [];

        foreach ($have as $key) {
            $shape = [
                'columns' => $key['columns'],
                'on' => $key['foreign_table'],
                'references' => $key['foreign_columns'],
                'on_delete' => $this->action($key['on_delete'] ?? null, $driver),
                'on_update' => $this->action($key['on_update'] ?? null, $driver),
                'verified' => ($key['definition_verified'] ?? false) === true,
            ];
            // SQLite reports no constraint names: match by columns and referenced table instead.
            $actual[$driver === 'sqlite' ? $this->signature($shape) : Values::string($key['name'])] = $shape;
        }

        $matched = [];

        foreach ($want as $name => $shape) {
            $key = $driver === 'sqlite' ? $this->signature($shape) : $name;

            if (! isset($actual[$key])) {
                $findings[] = new SchemaFinding($table, 'missing-foreign-key', $name, $this->foreign($shape));
            } else {
                $expected = $this->expectedForeign($shape, $driver);
                $observed = $actual[$key];
                $verified = $observed['verified'];
                unset($observed['verified']);

                if ($expected === null || ! $verified || $observed['on_delete'] === null || $observed['on_update'] === null) {
                    $findings[] = new SchemaFinding($table, 'foreign-key-definition-unverified', $name);
                } elseif ($observed !== $expected) {
                    $findings[] = new SchemaFinding($table, 'foreign-key-shape', $name, $this->foreign($expected), $this->foreign($observed));
                }
            }

            $matched[$key] = true;
        }

        foreach (array_diff_key($actual, $matched) as $key => $shape) {
            $findings[] = new SchemaFinding($table, 'unexpected-foreign-key', $key, '', $this->foreign($shape));
        }

        return $findings;
    }

    private function action(mixed $action, string $driver): ?string
    {
        if (! is_string($action)) {
            return null;
        }
        $action = strtolower($action);

        if (! in_array($action, ['no action', 'restrict', 'cascade', 'set null', 'set default'], true)) {
            return null;
        }

        // InnoDB has immediate constraints: RESTRICT and NO ACTION are equivalent.
        if ($driver === 'mysql' && $action === 'restrict') {
            return 'no action';
        }

        if ($driver === 'mysql' && $action === 'set default') {
            return null;
        }

        return $action;
    }

    /**
     * @param  array{columns: list<string>, on: string, references: list<string>, on_delete: string, on_update: string, definition?: array<string, mixed>}  $shape
     * @return array{columns: list<string>, on: string, references: list<string>, on_delete: string, on_update: string}|null
     */
    private function expectedForeign(array $shape, string $driver): ?array
    {
        $definition = $shape['definition'] ?? null;

        if (! is_array($definition)) {
            return null;
        }
        $allowed = ['name', 'index', 'columns', 'on', 'references', 'onDelete', 'onUpdate', 'algorithm', 'operatorClass'];

        if (($definition['algorithm'] ?? null) !== null || ($definition['operatorClass'] ?? null) !== null) {
            return null;
        }

        if (array_diff(array_keys($definition), $allowed) !== []) {
            return null;
        }

        if (($definition['name'] ?? null) !== 'foreign') {
            return null;
        }
        $delete = $this->action($shape['on_delete'], $driver);
        $update = $this->action($shape['on_update'], $driver);

        if ($delete === null || $update === null) {
            return null;
        }

        return ['columns' => $shape['columns'], 'on' => $shape['on'], 'references' => $shape['references'], 'on_delete' => $delete, 'on_update' => $update];
    }

    /** @param  array{columns: list<string>, on: string, references: list<string>, on_delete: string|null, on_update: string|null, ...}  $shape */
    private function signature(array $shape): string
    {
        return implode(',', $shape['columns']).'->'.$shape['on'];
    }

    /** @param  array{columns: list<string>, on: string, references: list<string>, on_delete: string|null, on_update: string|null, ...}  $shape */
    private function foreign(array $shape): string
    {
        return '('.implode(',', $shape['columns']).') -> '.$shape['on'].'('.implode(',', $shape['references']).') on delete '.$shape['on_delete'].' on update '.$shape['on_update'];
    }

    /** @param  array{columns: list<string>, unique: bool, algorithm?: string|null}  $index */
    private function index(array $index): string
    {
        return ($index['unique'] ? 'unique ' : '').'('.implode(',', $index['columns']).')'.' '.($index['algorithm'] ?? 'unknown method');
    }
}
