<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Exceptions;

use RuntimeException;
use Throwable;

final class MigrateException extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 422,
        string $message = '',
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, 0, $previous);
    }
}
