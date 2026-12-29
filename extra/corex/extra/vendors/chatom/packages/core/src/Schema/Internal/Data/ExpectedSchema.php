<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Data;

use Packman\Attributes\Internal;

/**
 * The schema the recorded steps would produce, keyed by database table name (connection prefix included).
 * Column types are Blueprint types ('uuid', 'string', 'unsignedBigInteger' …); TypeMap maps them per driver.
 *
 * @phpstan-type Column array{type: string, nullable: bool, ...<string, mixed>}
 * @phpstan-type Table array{
 *     columns: array<string, Column>,
 *     primary: list<string>,
 *     primary_definition?: array<string, mixed>,
 *     index_definitions?: array<string, array<string, mixed>>,
 *     indexes: array<string, array{columns: list<string>, unique: bool}>,
 *     foreign: array<string, array{columns: list<string>, on: string, references: list<string>, on_delete: string, on_update: string, definition: array<string, mixed>}>,
 *     objects: array<string, array{kind: string, definition: string}>
 * }
 */
#[Internal]
final class ExpectedSchema
{
    /** @var array<string, Table> */
    public array $tables = [];

    /** @return list<string> */
    public function tableNames(): array
    {
        $names = array_keys($this->tables);
        sort($names);

        return $names;
    }
}
