<?php

declare(strict_types=1);

namespace Flex\Kernel\Support;

use RuntimeException;
use stdClass;
use Stringable;

/**
 * Strict, non-coercive extractor for untyped persistence rows, cache payloads,
 * and transport maps at package boundaries.
 */
final class TypedValue
{
    private const string INTEGER_PATTERN = '/^-?(?:0|[1-9][0-9]*)$/D';

    private const string UNSIGNED_DECIMAL_PATTERN = '/^(?:0|[1-9][0-9]*)$/D';

    public static function field(object $row, string $name): mixed
    {
        $fields = get_object_vars($row);

        if (! array_key_exists($name, $fields)) {
            throw new RuntimeException('Missing stored field: '.$name);
        }

        return $fields[$name];
    }

    public static function text(mixed $value, bool $strictString = false): string
    {
        if ($strictString) {
            if (! is_string($value)) {
                throw new RuntimeException('Expected a database text value.');
            }

            return $value;
        }

        if (! is_string($value) && ! is_int($value) && ! $value instanceof Stringable) {
            throw new RuntimeException('Expected a text value.');
        }

        return (string) $value;
    }

    public static function nullableText(mixed $value, bool $strictString = false): ?string
    {
        return $value === null ? null : self::text($value, $strictString);
    }

    public static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match(self::INTEGER_PATTERN, $value) === 1) {
            if ($value === '-0') {
                return 0;
            }

            $integer = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($integer)) {
                return $integer;
            }
        }

        throw new RuntimeException('Expected a database integer within the native range.');
    }

    public static function nullableInteger(mixed $value): ?int
    {
        return $value === null ? null : self::integer($value);
    }

    public static function decimal(mixed $value): string
    {
        if ((! is_string($value) && ! is_int($value)) || preg_match(self::UNSIGNED_DECIMAL_PATTERN, (string) $value) !== 1) {
            throw new RuntimeException('Expected an unsigned database decimal value.');
        }

        return (string) $value;
    }

    public static function row(mixed $value): stdClass
    {
        if (! $value instanceof stdClass) {
            throw new RuntimeException('Expected a database result row.');
        }

        return $value;
    }

    public static function boolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }

        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }

        throw new RuntimeException('Expected a boolean value.');
    }

    /** @return array<string, mixed> */
    public static function map(mixed $value): array
    {
        if (! is_array($value)) {
            throw new RuntimeException('Expected a map.');
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new RuntimeException('Expected string map keys.');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    public static function arrayValue(mixed $value): array
    {
        if (! is_array($value)) {
            throw new RuntimeException('Expected an array.');
        }

        return $value;
    }

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new RuntimeException('Expected a string list.');
        }

        $result = [];
        foreach ($value as $item) {
            $result[] = self::text($item);
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public static function maps(mixed $value): array
    {
        $result = [];
        foreach (self::arrayValue($value) as $item) {
            $result[] = self::map($item);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    public static function sameMap(array $left, array $right): bool
    {
        return self::canonical($left) === self::canonical($right);
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
