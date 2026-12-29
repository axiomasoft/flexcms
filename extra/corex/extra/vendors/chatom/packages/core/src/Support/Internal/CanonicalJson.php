<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * A decoded JSON value with every object's keys sorted, lists kept in order. MySQL's JSON type stores object keys in
 * its own order, so two documents are the same when their canonical forms are identical.
 */
#[Internal]
final class CanonicalJson
{
    private const int MAX_DEPTH = 64;

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function of(array $value, int $depth = 1): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('Canonical JSON exceeds maximum nesting depth.');
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::of($item, $depth + 1);
            }
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
