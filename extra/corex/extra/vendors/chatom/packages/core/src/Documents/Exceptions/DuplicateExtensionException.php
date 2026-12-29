<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised when two extension definitions claim the same slug. The registry NEVER
 * silently overwrites a registered slug (last-write-wins is the documented
 * Mattermost pitfall): a collision is a configuration error surfaced loudly at
 * boot, not a quiet shadow of a built-in.
 */
#[Api(since: '1.0')]
final class DuplicateExtensionException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::DuplicateExtension->value, ErrorCode::DuplicateExtension->category(), $message, $context);
    }
}
