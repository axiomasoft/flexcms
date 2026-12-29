<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Illuminate\Database\Connection;
use LogicException;
use Packman\Attributes\Internal;
use RuntimeException;
use stdClass;
use Tenant\Postgres\Enums\OperationStatus;

/**
 * Typed property and config accessors over catalog database rows.
 *
 * @internal
 */
#[Internal]
final class DbRow
{
    public static function expect(mixed $row, string $context = 'Expected database row object.'): object
    {
        return is_object($row) ? $row : throw new LogicException($context);
    }

    public static function raw(object $row, string $field): mixed
    {
        if ($row instanceof stdClass) {
            return property_exists($row, $field) ? $row->{$field} : null;
        }

        return get_object_vars($row)[$field] ?? null;
    }

    /** The `status` column of an operation or provision-attempt row. */
    public static function operationStatus(object $row): OperationStatus
    {
        return OperationStatus::from(self::str($row, 'status'));
    }

    public static function str(object $row, string $field): string
    {
        $value = self::raw($row, $field);
        if (! is_string($value)) {
            throw new LogicException("Database field [{$field}] must be a string.");
        }

        return $value;
    }

    public static function optStr(object $row, string $field): ?string
    {
        $value = self::raw($row, $field);
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new LogicException("Database field [{$field}] must be a string or null.");
        }

        return $value;
    }

    public static function int(object $row, string $field): int
    {
        try {
            return DatabaseValue::integer(self::raw($row, $field));
        } catch (RuntimeException $exception) {
            throw new LogicException("Database field [{$field}] must be an integer.", 0, $exception);
        }
    }

    public static function bool(object $row, string $field): bool
    {
        $value = self::raw($row, $field);
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if ($value === 't' || $value === '1') {
            return true;
        }
        if ($value === 'f' || $value === '0') {
            return false;
        }

        throw new LogicException("Database field [{$field}] must be a boolean.");
    }

    /** @return array<string, mixed> */
    public static function configMap(Connection $connection): array
    {
        $config = $connection->getConfig();
        if (! is_array($config)) {
            return [];
        }

        $map = [];
        foreach ($config as $key => $value) {
            if (is_string($key)) {
                $map[$key] = $value;
            }
        }

        if (($map['search_path'] ?? null) === 'public') {
            unset($map['search_path']);
        }
        if (($map['schema'] ?? null) === 'public') {
            unset($map['schema']);
        }
        if (($map['direct'] ?? null) === []) {
            unset($map['direct']);
        }

        return $map;
    }
}
