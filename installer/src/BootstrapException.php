<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use RuntimeException;
use Throwable;

final class BootstrapException extends RuntimeException
{
    /**
     * @param  array<string, scalar|null>  $context
     */
    public function __construct(
        public readonly string $stage,
        public readonly string $errorCode,
        string $message,
        public readonly string $operatorAction = 'inspect_diagnostics_and_retry',
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
