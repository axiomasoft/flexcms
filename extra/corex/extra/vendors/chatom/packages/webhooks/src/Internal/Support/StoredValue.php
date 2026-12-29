<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Support;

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

    public static function integer(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected a scalar storage value.');
    }
}
