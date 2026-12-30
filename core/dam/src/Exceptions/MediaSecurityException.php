<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Exceptions;

use RuntimeException;

final class MediaSecurityException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $statusCode = 422,
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $reason, $statusCode, $previous);
    }
}
