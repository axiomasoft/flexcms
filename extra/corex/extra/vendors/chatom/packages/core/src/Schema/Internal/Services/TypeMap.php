<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Blueprint column type => `type_name` reported by Schema::getColumns() per driver (PostgreSQL: pg_type.typname,
 * MySQL: information_schema data_type, SQLite: declared type). Only the types SpaceSchema steps use are listed; an
 * unlisted type is a doctor finding, never a silent match. PostgreSQL/MySQL rows are VERIFY-AT-EXEC (CI jobs).
 */
#[Internal]
final class TypeMap
{
    private const array MAP = [
        'sqlite' => [
            'uuid' => 'varchar', 'char' => 'varchar', 'string' => 'varchar', 'text' => 'text', 'json' => 'text',
            'bigInteger' => 'integer', 'integer' => 'integer', 'smallInteger' => 'integer', 'tinyInteger' => 'integer',
            'boolean' => 'tinyint', 'dateTime' => 'datetime', 'double' => 'double',
        ],
        'pgsql' => [
            'uuid' => 'uuid', 'char' => 'bpchar', 'string' => 'varchar', 'text' => 'text', 'json' => 'json',
            'bigInteger' => 'int8', 'integer' => 'int4', 'smallInteger' => 'int2', 'tinyInteger' => 'int2',
            'boolean' => 'bool', 'dateTime' => 'timestamp', 'double' => 'float8', 'tsvector' => 'tsvector',
        ],
        'mysql' => [
            'uuid' => 'char', 'char' => 'char', 'string' => 'varchar', 'text' => 'text', 'json' => 'json',
            'bigInteger' => 'bigint', 'integer' => 'int', 'smallInteger' => 'smallint', 'tinyInteger' => 'tinyint',
            'boolean' => 'tinyint', 'dateTime' => 'datetime', 'double' => 'double',
        ],
    ];

    public static function expected(string $driver, string $blueprintType): ?string
    {
        return self::MAP[$driver][$blueprintType] ?? null;
    }
}
