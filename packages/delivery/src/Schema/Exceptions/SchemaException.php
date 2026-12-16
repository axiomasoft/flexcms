<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Exceptions;

use RuntimeException;
use Throwable;

abstract class SchemaException extends RuntimeException
{
    /** @param array<string, mixed> $context */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct("[{$errorCode}] {$message}", 0, $previous);
    }
}
