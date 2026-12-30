<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Internal;

use Packman\Attributes\Internal;
use RuntimeException;
use Stringable;

/** @internal Validate untyped persistence and transport values at the package boundary. */
#[Internal]
final class Value
{
    public static function field(object $row, string $name): mixed
    {
        $fields = get_object_vars($row);

        if (! array_key_exists($name, $fields)) {
            throw new RuntimeException('Missing stored field: '.$name);
        }

        return $fields[$name];
    }

    public static function text(mixed $value): string
    {
        if (! is_string($value) && ! is_int($value) && ! $value instanceof Stringable) {
            throw new RuntimeException('Expected a text value.');
        }

        return (string) $value;
    }

    public static function nullableText(mixed $value): ?string
    {
        return $value === null ? null : self::text($value);
    }

    public static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1) {
            $integer = (int) $value;

            if ((string) $integer === $value || $value === '-0') {
                return $integer;
            }
        }

        throw new RuntimeException('Expected a database integer within the native range.');
    }

    /** @param array<string, mixed> $left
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
}
