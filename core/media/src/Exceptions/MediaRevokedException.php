<?php

declare(strict_types=1);

namespace CoreX\Media\Exceptions;

use RuntimeException;

final class MediaRevokedException extends RuntimeException
{
    public function __construct(
        public readonly string $fileId,
        string $message = 'Media asset has been revoked.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 410, $previous);
    }
}
