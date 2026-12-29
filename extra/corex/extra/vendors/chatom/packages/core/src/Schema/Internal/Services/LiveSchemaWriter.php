<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\SchemaObject;
use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;

/** Executes a step's DDL on the space connection (inside the migration's transaction on PostgreSQL). */
#[Internal]
final readonly class LiveSchemaWriter implements SchemaWriter
{
    public function __construct(private Connection $connection)
    {
        // wrapTable()/check DDL read the schema grammar, which Laravel sets lazily with the first schema builder.
        $connection->getSchemaBuilder();
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function create(string $table, Closure $define): void
    {
        $this->connection->getSchemaBuilder()->create($table, $define);
    }

    public function alter(string $table, Closure $define): void
    {
        $this->connection->getSchemaBuilder()->table($table, $define);
    }

    public function drop(string $table): void
    {
        $this->connection->getSchemaBuilder()->dropIfExists($table);
    }

    public function createObject(SchemaObject $object): void
    {
        if ($object->kind !== SchemaObject::CHECK) {
            $this->connection->statement($object->up);

            return;
        }

        if ($this->connection->getDriverName() === 'sqlite') {
            return;
        }

        $grammar = $this->connection->getSchemaGrammar();
        $this->connection->statement(sprintf(
            'alter table %s add constraint %s check (%s)',
            $grammar->wrapTable($object->table),
            $grammar->wrap($object->name),
            $object->expression,
        ));
    }

    public function dropObject(SchemaObject $object): void
    {
        if ($object->kind !== SchemaObject::CHECK) {
            $this->connection->statement($object->down);

            return;
        }

        $grammar = $this->connection->getSchemaGrammar();
        $sql = match ($this->connection->getDriverName()) {
            'mysql' => 'alter table %s drop check %s',
            'pgsql' => 'alter table %s drop constraint if exists %s',
            default => null,
        };

        if ($sql !== null) {
            $this->connection->statement(sprintf($sql, $grammar->wrapTable($object->table), $grammar->wrap($object->name)));
        }
    }

    /** @param  Closure(Connection): void  $work */
    public function backfill(Closure $work): void
    {
        $work($this->connection);
    }
}
