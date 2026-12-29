<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Operations\Enums\ReceiptCode;
use LogicException;
use Packman\Attributes\Api;

/**
 * The caller key already committed a different intent. Nothing was written.
 * HTTP status for this code belongs to a later item.
 */
#[Api(since: '1.0')]
final class ReceiptConflictException extends ChatomException
{
    public static function fromCode(ReceiptCode $receiptCode): self
    {
        $code = match ($receiptCode) {
            ReceiptCode::FingerprintMismatch => ErrorCode::FingerprintMismatch,
            ReceiptCode::FingerprintVersion => ErrorCode::FingerprintVersion,
            default => throw new LogicException("Receipt conflict [{$receiptCode->value}] is not an error identity."),
        };

        return new self($code->value, $code->category(), $receiptCode->value);
    }
}
