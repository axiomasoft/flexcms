<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal;

use Chatom\Support\Internal\Values;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Copies JSON values without retaining PHP references or mutable objects. */
#[Internal]
final class ImmutableJson
{
    /** @return ($value is array ? array<array-key, mixed> : scalar|null) */
    public static function copy(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('JSON strings must be valid UTF-8.');
        }

        if ($depth > 64) {
            throw new InvalidArgumentException('JSON exceeds the document nesting limit.');
        }

        if (is_array($value)) {
            $copy = [];
            foreach ($value as $key => $entry) {
                if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                    throw new InvalidArgumentException('JSON object keys must be valid UTF-8.');
                }
                $copy[$key] = self::copy($entry, $depth + 1);
            }

            return $copy;
        }

        if ($value === null || is_bool($value) || is_int($value) || is_string($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }

        throw new InvalidArgumentException('Only immutable JSON values are permitted.');
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<string, mixed>
     */
    public static function object(array $value): array
    {
        if ($value !== [] && array_is_list($value)) {
            throw new InvalidArgumentException('Expected a JSON object.');
        }
        $copy = [];
        foreach ($value as $key => $entry) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                throw new InvalidArgumentException('JSON object keys must be valid UTF-8.');
            }
            $copy[$key] = self::copy($entry);
        }

        return Values::record($copy);
    }
}
