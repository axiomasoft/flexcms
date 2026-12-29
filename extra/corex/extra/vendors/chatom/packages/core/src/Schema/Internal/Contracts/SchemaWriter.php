<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Contracts;

use Chatom\Schema\Internal\Data\SchemaObject;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * Where SpaceSchema sends a step's DDL: executed against the space connection (LiveSchemaWriter) or recorded into the
 * expected schema without touching the database (RecordingSchemaWriter, used by doctor/repair/status).
 * Table names are application-side names; the connection prefix is added by Laravel's grammar.
 */
#[Internal]
interface SchemaWriter
{
    public function connection(): Connection;

    /** @param  Closure(Blueprint): void  $define */
    public function create(string $table, Closure $define): void;

    /** @param  Closure(Blueprint): void  $define */
    public function alter(string $table, Closure $define): void;

    public function drop(string $table): void;

    public function createObject(SchemaObject $object): void;

    public function dropObject(SchemaObject $object): void;

    /**
     * Data work of a step (e.g. space_state row, backfills). Recording skips it.
     *
     * @param  Closure(Connection): void  $work
     */
    public function backfill(Closure $work): void;
}
