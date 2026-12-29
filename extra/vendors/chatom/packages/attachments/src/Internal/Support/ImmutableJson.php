<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Support;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Detaches metadata references and admits only immutable JSON values. */
#[Internal]
final class ImmutableJson
{
    /**
     * @param  array<array-key, mixed>  $metadata
     * @return array<string, mixed>
     */
    public static function object(array $metadata): array
    {
        if ($metadata !== [] && array_is_list($metadata)) {
            throw new InvalidArgumentException('Expected a JSON object.');
        }

        $copy = [];
        foreach ($metadata as $key => $value) {
            self::validateKey($key);
            $copy[(string) $key] = self::copyValue($value);
        }

        return $copy;
    }

    private static function copyValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 64) {
            throw new InvalidArgumentException('JSON exceeds the document nesting limit.');
        }

        if (is_array($value)) {
            $copy = [];
            foreach ($value as $key => $entry) {
                self::validateKey($key);
                $copy[$key] = self::copyValue($entry, $depth + 1);
            }

            return $copy;
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('JSON strings must be valid UTF-8.');
        }

        if ($value === null || is_bool($value) || is_int($value) || is_string($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }

        throw new InvalidArgumentException('Only immutable JSON values are permitted.');
    }

    private static function validateKey(int|string $key): void
    {
        if (is_string($key) && preg_match('//u', $key) !== 1) {
            throw new InvalidArgumentException('JSON object keys must be valid UTF-8.');
        }
    }
}
