<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Exceptions;

use RuntimeException;
use Throwable;

final class PickupDomainException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        int $httpStatus = 422,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }
}
