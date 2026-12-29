<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Exceptions;

use RuntimeException;
use Throwable;

final class FormException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus = 422,
        string $message = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, $httpStatus, $previous);
    }
}
