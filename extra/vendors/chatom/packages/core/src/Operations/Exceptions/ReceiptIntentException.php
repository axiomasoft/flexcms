<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * The caller asked for a receipt that cannot be stored: an empty key part,
 * or a completion that is not `created` or `unchanged`. No row is written
 * when this is raised before the insert.
 */
#[Api(since: '1.0')]
final class ReceiptIntentException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ReceiptIntent->value, ErrorCode::ReceiptIntent->category(), $message, $context);
    }
}
