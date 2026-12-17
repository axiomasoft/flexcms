<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery;

use RuntimeException;
use Throwable;

final class RecoveryException extends RuntimeException
{
    /** @param array<string, mixed> $context */
    public function __construct(
        public readonly string $phase,
        public readonly string $reasonCode,
        string $message,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
