<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised when a slug is requested from the node registry that was never
 * registered (neither built in nor contributed by an enabled plugin). The write
 * boundary maps this to a content rejection (extension_not_registered) so a
 * document may only carry registered extension slugs.
 */
#[Api(since: '1.0')]
final class UnknownExtensionException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::UnknownExtension->value, ErrorCode::UnknownExtension->category(), $message, $context);
    }
}
