<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final class ReadInputs
{
    /**
     * @template T of object
     *
     * @param  array<array-key, mixed>  $values
     * @param  class-string<T>  $type
     * @return list<T>
     */
    public static function bounded(array $values, string $type, int $max = 500): array
    {
        if (! array_is_list($values) || count($values) > $max) {
            throw new InvalidArgumentException("Expected a list of at most {$max} values.");
        }
        $valid = [];
        foreach ($values as $value) {
            if (! $value instanceof $type) {
                throw new InvalidArgumentException("Expected {$type}.");
            }
            $valid[] = $value;
        }

        return $valid;
    }

    public static function identifier(string $identifier): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new InvalidArgumentException('Expected a SQL identifier, never an expression.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    public static function strings(array $values): array
    {
        if (! array_is_list($values)) {
            throw new InvalidArgumentException('Expected a list of strings.');
        }
        $valid = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new InvalidArgumentException('Expected a string.');
            }
            $valid[] = $value;
        }

        return $valid;
    }
}
