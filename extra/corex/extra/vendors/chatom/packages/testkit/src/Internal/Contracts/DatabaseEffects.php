<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Contracts;

use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;

/** Snapshot all rows so unauthorized/replay checks include receipts and outbox writes. */
#[Internal]
final class DatabaseEffects
{
    /** @return array<string, list<array<string, mixed>>> */
    public static function snapshot(Connection $connection): array
    {
        $schema = match ($connection->getDriverName()) {
            'mysql' => $connection->getDatabaseName(),
            'pgsql' => self::postgresSchema($connection),
            default => null,
        };
        $tables = $connection->getSchemaBuilder()->getTableListing($schema, schemaQualified: false);
        sort($tables);
        $result = [];

        $prefix = $connection->getTablePrefix();

        foreach ($tables as $physical) {
            // getTableListing returns the physical name. table() applies the connection prefix again.
            $queryName = $physical;

            if ($prefix !== '' && str_starts_with($queryName, $prefix)) {
                $queryName = substr($queryName, strlen($prefix));
            }
            $rows = $connection->table($queryName)->get()->map(static fn (object $row): array => StoredValue::map(get_object_vars($row)))->values()->all();
            usort($rows, static fn (array $left, array $right): int => strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR)));
            $result[$physical] = $rows;
        }

        return $result;
    }

    /** The schema this connection writes. A comma-separated search_path uses its first entry. */
    private static function postgresSchema(Connection $connection): string
    {
        $path = $connection->getConfig('search_path') ?? 'public';

        if (is_array($path)) {
            $path = $path[0] ?? 'public';
        }

        $first = trim(explode(',', StoredValue::string($path))[0], " \t\"'");

        return $first !== '' ? $first : 'public';
    }
}
