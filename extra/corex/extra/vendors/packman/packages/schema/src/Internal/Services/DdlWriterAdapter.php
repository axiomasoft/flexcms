<?php

declare(strict_types=1);

namespace Packman\Schema\Internal\Services;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Compiler\SchemaDdlWriter;
use Packman\Schema\Internal\Contracts\SchemaWriter;
use Packman\Schema\Internal\Data\SchemaObject;

/** Adapts a public {@see SchemaDdlWriter} SPI implementation to the internal {@see SchemaWriter} sink. */
#[Internal]
final readonly class DdlWriterAdapter implements SchemaWriter
{
    public function __construct(private SchemaDdlWriter $writer) {}

    public function connection(): Connection
    {
        return $this->writer->connection();
    }

    public function create(string $table, Closure $define): void
    {
        $this->writer->create($table, $define);
    }

    public function alter(string $table, Closure $define): void
    {
        $this->writer->alter($table, $define);
    }

    public function drop(string $table): void
    {
        $this->writer->drop($table);
    }

    public function createObject(SchemaObject $object): void
    {
        if ($object->kind === SchemaObject::CHECK) {
            $this->writer->createCheck($object->table, $object->name, $object->expression);

            return;
        }

        $this->writer->createRawObject($object->kind, $object->name, $object->table, $object->up, $object->down);
    }

    public function dropObject(SchemaObject $object): void
    {
        if ($object->kind === SchemaObject::CHECK) {
            $this->writer->dropCheck($object->table, $object->name);

            return;
        }

        $this->writer->dropRawObject($object->kind, $object->name, $object->table, $object->down);
    }

    public function backfill(Closure $work): void
    {
        $this->writer->backfill($work);
    }
}
