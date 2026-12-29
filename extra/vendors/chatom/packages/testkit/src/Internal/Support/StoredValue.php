<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Support;

use Packman\Attributes\Internal;
use Stringable;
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

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        if (! is_array($value)) {
            throw new UnexpectedValueException('Expected a list of stored strings.');
        }

        return array_map(self::string(...), array_values($value));
    }

    public static function integer(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected a scalar storage value.');
    }
}
