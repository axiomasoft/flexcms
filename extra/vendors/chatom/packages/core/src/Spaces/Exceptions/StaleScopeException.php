<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Errors\Enums\ErrorCode;
use Packman\Attributes\Api;

/**
 * Raised when a queued/event scope was serialized against a different compiled
 * definition generation than the worker now holds. Fail closed; never infer
 * space or actor from ambient request/container state.
 */
#[Api(since: '1.0')]
final class StaleScopeException extends InvalidConfigurationException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::StaleScope->value, ErrorCode::StaleScope->category(), $message, $context);
    }
}
