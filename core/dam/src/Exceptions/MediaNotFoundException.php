<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Exceptions;

use RuntimeException;

final class MediaNotFoundException extends RuntimeException
{
    public function __construct(string $message = 'Media asset not found.', ?\Throwable $previous = null)
    {
        parent::__construct($message, 404, $previous);
    }
}
