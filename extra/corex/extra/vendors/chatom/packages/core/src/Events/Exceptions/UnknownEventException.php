<?php

declare(strict_types=1);

namespace Chatom\Events\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * A wire key that is not in the registry. Callers ignore additive unknowns.
 */
#[Api(since: '1.0')]
final class UnknownEventException extends ChatomException
{
    public static function forWireKey(string $wireKey): self
    {
        return new self(ErrorCode::UnknownEvent->value, ErrorCode::UnknownEvent->category(), "Unknown chatom event [{$wireKey}].");
    }
}
