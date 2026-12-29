<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * PostgreSQL isolation is explicit. SQLite has no equivalent session proof,
 * and a level cannot be changed after the caller has already opened the transaction.
 */
#[Api(since: '1.0')]
final class ReceiptIsolationException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ReceiptIsolation->value, ErrorCode::ReceiptIsolation->category(), $message, $context);
    }
}
