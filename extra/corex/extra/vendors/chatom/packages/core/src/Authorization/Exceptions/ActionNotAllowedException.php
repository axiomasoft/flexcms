<?php

declare(strict_types=1);

namespace Chatom\Authorization\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ActionNotAllowedException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ActionNotAllowed->value, ErrorCode::ActionNotAllowed->category(), $message, $context);
    }
}
