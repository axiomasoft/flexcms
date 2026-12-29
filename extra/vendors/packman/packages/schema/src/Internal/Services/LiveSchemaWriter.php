<?php

declare(strict_types=1);

namespace Packman\Schema\Internal\Services;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Compiler\SchemaDdlWriter;
use Packman\Schema\Internal\Contracts\SchemaWriter;
use Packman\Schema\Internal\Data\SchemaObject;

/** Executes a step's DDL on the space connection. */
#[Internal]
final readonly class LiveSchemaWriter implements SchemaDdlWriter, SchemaWriter
{
    public function __construct(private Connection $connection)
    {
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

    public function createCheck(string $table, string $name, string $expression): void
    {
        if ($this->connection->getDriverName() === 'sqlite') {
            return;
        }

        $grammar = $this->connection->getSchemaGrammar();
        $this->connection->statement(sprintf(
            'alter table %s add constraint %s check (%s)',
            $grammar->wrapTable($table),
            $grammar->wrap($name),
            $expression,
        ));
    }

    public function dropCheck(string $table, string $name): void
    {
        $grammar = $this->connection->getSchemaGrammar();
        $sql = match ($this->connection->getDriverName()) {
            'mysql', 'mariadb' => 'alter table %s drop check %s',
            'pgsql' => 'alter table %s drop constraint if exists %s',
            default => null,
        };

        if ($sql !== null) {
            $this->connection->statement(sprintf($sql, $grammar->wrapTable($table), $grammar->wrap($name)));
        }
    }

    public function createRawObject(string $kind, string $name, string $table, string $up, string $down): void
    {
        $this->connection->statement($up);
    }

    public function dropRawObject(string $kind, string $name, string $table, string $down): void
    {
        $this->connection->statement($down);
    }

    public function createObject(SchemaObject $object): void
    {
        if ($object->kind !== SchemaObject::CHECK) {
            $this->createRawObject($object->kind, $object->name, $object->table, $object->up, $object->down);

            return;
        }

        $this->createCheck($object->table, $object->name, $object->expression);
    }

    public function dropObject(SchemaObject $object): void
    {
        if ($object->kind !== SchemaObject::CHECK) {
            $this->dropRawObject($object->kind, $object->name, $object->table, $object->down);

            return;
        }

        $this->dropCheck($object->table, $object->name);
    }

    public function backfill(Closure $work): void
    {
        $work($this->connection);
    }
}
