<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Exceptions;

use RuntimeException;
use Throwable;

final class ExtensionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus = 403,
        string $message = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, $httpStatus, $previous);
    }
}
