<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised by the action round-trip when an action is posted to
 * an extension instance whose registered definition is NOT interactive (it declares
 * no handler). A render-only node (a static map, a link card) has no server-side
 * action contract, so the endpoint rejects the request rather than inventing one.
 * The HTTP layer maps this to 422 (the request is well-formed but unprocessable for
 * this extension-node).
 */
#[Api(since: '1.0')]
final class ExtensionNotInteractiveException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ExtensionNotInteractive->value, ErrorCode::ExtensionNotInteractive->category(), $message, $context);
    }
}
