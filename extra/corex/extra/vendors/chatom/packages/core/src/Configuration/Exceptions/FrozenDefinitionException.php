<?php

declare(strict_types=1);

namespace Chatom\Configuration\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Packman\Attributes\Api;

/**
 * Raised when a compiled space (or other frozen definition) is mutated. The
 * builder surface stays public for compiler input; after freeze the snapshot
 * copy is immutable for that configuration generation.
 */
#[Api(since: '1.0')]
final class FrozenDefinitionException extends InvalidConfigurationException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::FrozenDefinition->value, ErrorCode::FrozenDefinition->category(), $message, $context);
    }
}
