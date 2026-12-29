<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised by the action round-trip when the targeted instance
 * cannot be acted on: the document carries no `extension` node with the given
 * instanceId, or a stateful kind is missing its child row (a row a send/edit should
 * always have created — an error state, never silently created here). The HTTP
 * layer maps this to 404, symmetric with MessageNotFoundException.
 */
#[Api(since: '1.0')]
final class ExtensionInstanceNotFoundException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ExtensionInstanceNotFound->value, ErrorCode::ExtensionInstanceNotFound->category(), $message, $context);
    }
}
