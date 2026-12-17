<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

use RuntimeException;

final class ReceiverConflictException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, 409);
    }
}
