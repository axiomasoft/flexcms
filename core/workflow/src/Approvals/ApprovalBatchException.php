<?php

declare(strict_types=1);

namespace Flex\Workflow\Approvals;

use RuntimeException;
use Throwable;

final class ApprovalBatchException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
