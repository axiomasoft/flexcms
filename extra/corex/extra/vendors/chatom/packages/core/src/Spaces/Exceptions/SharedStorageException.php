<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Errors\Enums\ErrorCode;
use Packman\Attributes\Api;

/**
 * Raised when two space ids resolve to the same physical tables without an
 * explicit alias. Shared isolation is unsupported; name the second id as
 * `aliasOf($target)` or give it dedicated tables.
 */
#[Api(since: '1.0')]
final class SharedStorageException extends InvalidConfigurationException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::SharedStorage->value, ErrorCode::SharedStorage->category(), $message, $context);
    }
}
