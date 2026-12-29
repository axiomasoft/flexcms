<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\SchemaObject;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Replays steps into an ExpectedSchema without executing anything: Blueprints are built against the space connection
 * only to read their columns and commands. The connection is never written to (backfill() is skipped).
 */
#[Internal]
final readonly class RecordingSchemaWriter implements SchemaWriter
{
    public ExpectedSchema $schema;

    public function __construct(private Connection $connection)
    {
        // Blueprint reads the schema grammar, which Laravel sets lazily with the first schema builder.
        $connection->getSchemaBuilder();
        $this->schema = new ExpectedSchema;
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function create(string $table, Closure $define): void
    {
        $name = $this->connection->getTablePrefix().$table;

        if (isset($this->schema->tables[$name])) {
            throw new LogicException("Recorded schema already has table [{$name}].");
        }

        $this->schema->tables[$name] = ['columns' => [], 'primary' => [], 'indexes' => [], 'foreign' => [], 'objects' => []];
        $this->apply($name, new Blueprint($this->connection, $table, static function (Blueprint $blueprint) use ($define): void {
            // As Schema\Builder::create(): without the create command, columns would also be queued as commands.
            $blueprint->create();
            $define($blueprint);
        }));
    }

    public function alter(string $table, Closure $define): void
    {
        $name = $this->connection->getTablePrefix().$table;

        if (! isset($this->schema->tables[$name])) {
            throw new LogicException("Recorded schema has no table [{$name}] to alter.");
        }

        $this->apply($name, new Blueprint($this->connection, $table, $define));
    }

    public function drop(string $table): void
    {
        unset($this->schema->tables[$this->connection->getTablePrefix().$table]);
    }

    public function createObject(SchemaObject $object): void
    {
        if ($object->kind === SchemaObject::CHECK && $this->connection->getDriverName() === 'sqlite') {
            return;
        }

        $this->schema->tables[$this->connection->getTablePrefix().$object->table]['objects'][$object->name] = ['kind' => $object->kind, 'definition' => $object->kind === SchemaObject::CHECK ? $object->expression : $object->up];
    }

    public function dropObject(SchemaObject $object): void
    {
        unset($this->schema->tables[$this->connection->getTablePrefix().$object->table]['objects'][$object->name]);
    }

    /** @param  Closure(Connection): void  $work */
    public function backfill(Closure $work): void {}

    private function apply(string $name, Blueprint $blueprint): void
    {
        $table = &$this->schema->tables[$name];

        foreach ($blueprint->getColumns() as $column) {
            $columnName = Values::string($column->get('name'));

            if ($column->get('change', false) !== true && isset($table['columns'][$columnName])) {
                throw new LogicException("Recorded table [{$name}] already has column [{$columnName}].");
            }

            $table['columns'][$columnName] = [...Values::record($column->getAttributes()), 'type' => Values::string($column->get('type')), 'nullable' => $column->get('nullable', false) === true];

            if (in_array($column->get('type'), ['string', 'char', 'text'], true) || ($column->get('type') === 'uuid' && $this->connection->getDriverName() === 'mysql')) {
                // Explicit PG collations need a schema-qualified proof; unsupported ones are refused below.
                $table['columns'][$columnName]['effectiveCollation'] = $this->connection->getDriverName() === 'pgsql'
                    ? ($column->get('collation') === null ? 'pg_catalog.default' : null)
                    : ($column->get('collation') ?? ((bool) $blueprint->collation ? $blueprint->collation : $this->connection->getConfig('collation')));
            }

            if ($column->get('autoIncrement', false) === true) {
                $table['primary'] = [$columnName];
                $table['primary_definition'] = ['name' => 'primary', 'columns' => [$columnName], 'index' => null];
            }
        }

        foreach ($blueprint->getCommands() as $command) {
            if ($command instanceof ColumnDefinition) {
                continue;
            }

            $columns = Values::strings($command->get('columns'));
            $indexName = Values::string($command->get('index'));
            $commandName = Values::string($command->get('name'));

            if (in_array($commandName, ['primary', 'unique', 'index'], true)) {
                // Retain definition attrs even where this narrow proof cannot establish equivalence.
                $table['index_definitions'][$indexName] = Values::record($command->getAttributes());

                if ($commandName === 'primary') {
                    $table['primary_definition'] = Values::record($command->getAttributes());
                }
            }

            match ($commandName) {
                'create' => null,
                'primary' => $table['primary'] = $columns,
                'index', 'unique' => $table['indexes'][$indexName] = ['columns' => $columns, 'unique' => $commandName === 'unique'],
                'foreign' => $table['foreign'][$indexName] = [
                    'columns' => $columns,
                    'on' => $this->connection->getTablePrefix().Values::string($command->get('on')),
                    'references' => Values::strings($command->get('references')),
                    'on_delete' => strtolower(Values::string($command->get('onDelete', 'no action'))),
                    'on_update' => strtolower(Values::string($command->get('onUpdate', 'no action'))),
                    // Preserve ALL definition attributes; unknown modifiers may never disappear in proof.
                    'definition' => Values::record($command->getAttributes()),
                ],
                'dropColumn' => $table['columns'] = array_diff_key($table['columns'], array_flip($columns)),
                'dropIndex', 'dropUnique' => $this->forget($table['indexes'], $indexName, $name),
                'dropForeign' => $this->forget($table['foreign'], $indexName, $name),
                'dropPrimary' => $table['primary'] = [],
                default => throw new LogicException("Recording does not model the [{$commandName}] command (table [{$name}]); extend RecordingSchemaWriter together with the step."),
            };
        }
    }

    /**
     * @template T
     *
     * @param  array<string, T>  $list
     */
    private function forget(array &$list, string $key, string $table): void
    {
        if (! array_key_exists($key, $list)) {
            throw new LogicException("Recorded table [{$table}] has no [{$key}] to drop.");
        }

        unset($list[$key]);
    }
}
