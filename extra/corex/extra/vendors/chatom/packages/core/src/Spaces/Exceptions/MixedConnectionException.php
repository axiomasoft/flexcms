<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised when an atomic write would use a different physical connection than
 * the space storage identity that opened the transaction. Never silently fall
 * back to the application default.
 */
#[Api(since: '1.0')]
final class MixedConnectionException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::MixedConnection->value, ErrorCode::MixedConnection->category(), $message, $context);
    }
}
