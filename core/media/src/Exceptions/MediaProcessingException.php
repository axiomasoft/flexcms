<?php

declare(strict_types=1);

namespace CoreX\Media\Exceptions;

use RuntimeException;

final class MediaProcessingException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message = '',
        int $statusCode = 422,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $reason, $statusCode, $previous);
    }
}
