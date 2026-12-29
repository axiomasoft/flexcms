<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Support\Internal\Values;
use Illuminate\Database\QueryException;
use Packman\Attributes\Api;
use Throwable;

/**
 * The driver asked the caller to retry. Deadlock, serialization failure,
 * lock timeout and SQLite busy are not duplicate receipts.
 */
#[Api(since: '1.0')]
final class ReceiptContentionException extends ChatomException
{
    public function __construct(
        public readonly string $sqlstate,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct(ErrorCode::ReceiptContention->value, ErrorCode::ReceiptContention->category(), $message, ['sqlstate' => $sqlstate], $previous);
    }

    public static function fromQuery(Throwable $exception): self
    {
        $sqlstate = Values::string($exception instanceof QueryException ? ($exception->errorInfo[0] ?? $exception->getCode()) : $exception->getCode());

        return new self(
            sqlstate: $sqlstate !== '' ? $sqlstate : 'unknown',
            message: 'Receipt attempt must be retried.',
            previous: $exception,
        );
    }
}
