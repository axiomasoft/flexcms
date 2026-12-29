<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Support;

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
}
