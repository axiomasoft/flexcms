<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/** Full physical type, with a deliberately finite mapping. Unknown parameters never prove repair safe. */
#[Internal]
final class ColumnShape
{
    /** @param  array<string, mixed>  $column */
    public static function expected(string $driver, array $column): ?string
    {
        $type = Values::string($column['type']);
        $length = Values::string($column['length'] ?? 255);
        $precision = $column['precision'] ?? null;
        $integer = ['bigInteger' => 'bigint', 'integer' => 'integer', 'smallInteger' => 'smallint', 'tinyInteger' => 'smallint'];

        if ($driver === 'sqlite') {
            // SQLite does not enforce varchar lengths/decimal precision; repair cannot attest those promises.
            return match (true) {
                in_array($type, ['string', 'char', 'decimal'], true) => null,
                $type === 'boolean' => 'tinyint(1)',
                default => TypeMap::expected($driver, $type),
            };
        }
        $sql = match ($type) {
            'string' => "varchar({$length})",
            'char' => "char({$length})",
            'uuid' => $driver === 'pgsql' ? 'uuid' : 'char(36)',
            'decimal' => ($driver === 'pgsql' ? 'numeric' : 'decimal').'('.Values::string($column['total'] ?? 8).','.Values::string($column['places'] ?? 2).')',
            'dateTime', 'dateTimeTz', 'timestamp', 'timestampTz' => $driver === 'pgsql'
                ? 'timestamp'.($precision === null || $precision === 6 ? '' : '('.Values::string($precision).')').(str_ends_with($type, 'Tz') ? ' with time zone' : ' without time zone')
                : (str_starts_with($type, 'dateTime') ? 'datetime' : 'timestamp').((bool) $precision ? '('.Values::string($precision).')' : ''),
            'boolean' => $driver === 'pgsql' ? 'boolean' : 'tinyint(1)',
            'double' => $driver === 'pgsql' ? 'double precision' : 'double',
            'text', 'json', 'jsonb', 'date', 'tsvector' => $type,
            'binary' => $driver === 'mysql' && (bool) ($column['fixed'] ?? false) ? "binary({$length})" : null,
            default => $integer[$type] ?? null,
        };

        if ($driver === 'mysql' && isset($integer[$type])) {
            $sql = match ($type) {
                'integer' => 'int', 'tinyInteger' => 'tinyint', default => $sql,
            };

        }

        if ($driver === 'mysql' && (bool) ($column['unsigned'] ?? false)) {
            if (! isset($integer[$type]) && ! in_array($type, ['decimal', 'double', 'boolean'], true)) {
                return null;
            }

            $sql .= ' unsigned';
        }

        return $sql;
    }

    /** @param  array<string, mixed>  $column */
    public static function actual(string $driver, array $column): ?string
    {
        if (! isset($column['type'])) {
            return null;
        }
        $type = strtolower(trim(Values::string($column['type'])));

        if ($driver === 'pgsql') {
            return str_replace(['character varying', 'character('], ['varchar', 'char('], $type);
        }

        return $type;
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    public static function unsupported(array $column): array
    {
        // Preserve all attributes in the recorder. Defaults/comments are explicitly outside this design's repair proof.
        $known = ['name', 'type', 'nullable', 'length', 'total', 'places', 'precision', 'unsigned', 'autoIncrement', 'default', 'comment', 'change', 'effectiveCollation', 'collation'];

        return array_diff_key($column, array_flip($known));
    }
}
