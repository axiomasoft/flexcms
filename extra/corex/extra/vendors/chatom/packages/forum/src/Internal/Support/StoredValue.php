<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Support;

use Packman\Attributes\Internal;
use Stringable;
use TypeError;
use UnexpectedValueException;

/** Narrow driver values before the scalar coercion used by persisted identifiers. */
#[Internal]
final class StoredValue
{
    public static function string(mixed $value): string
    {
        if ($value === null || is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a scalar storage value.');
    }

    public static function key(mixed $value): int|string
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw new TypeError('Expected an integer or string model key.');
    }

    /** @return array<string, mixed> */
    public static function map(mixed $value): array
    {
        if (! is_array($value)) {
            throw new UnexpectedValueException('Expected a storage map.');
        }
        $map = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new UnexpectedValueException('Expected string storage keys.');
            }
            $map[$key] = $item;
        }

        return $map;
    }

    public static function integer(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected a scalar storage value.');
    }
}
