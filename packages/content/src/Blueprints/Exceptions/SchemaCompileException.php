<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Exceptions;

use RuntimeException;
use Throwable;

final class SchemaCompileException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 422, $previous);
    }
}
