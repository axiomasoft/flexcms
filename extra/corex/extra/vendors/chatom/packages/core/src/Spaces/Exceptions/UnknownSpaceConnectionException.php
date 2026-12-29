<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Errors\Enums\ErrorCode;
use Packman\Attributes\Api;

/**
 * Raised when a space names a database connection that is not declared in
 * `database.connections`. Fail closed before any atomic write.
 */
#[Api(since: '1.0')]
final class UnknownSpaceConnectionException extends InvalidConfigurationException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::UnknownSpaceConnection->value, ErrorCode::UnknownSpaceConnection->category(), $message, $context);
    }
}
