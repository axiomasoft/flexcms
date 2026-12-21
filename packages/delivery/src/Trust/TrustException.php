<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust;

use RuntimeException;
use Throwable;

final class TrustException extends RuntimeException
{
    /**
     * @param  array<string, scalar|null>  $context
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly string $stage,
        string $message,
        public readonly int $httpStatus = 400,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }
}
