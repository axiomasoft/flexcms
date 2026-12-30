<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Exceptions;

use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use Packman\Errors\Contracts\DescribesError;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Raised when no topology route matches an operationId (HTTP 503).
 */
final class TopologyRouteUnavailableException extends CodedException implements DescribesError
{
    public readonly string $errorCode;

    public readonly int $status;

    public function __construct(
        public readonly string $operationId,
    ) {
        $this->errorCode = OperationsErrorCode::TopologyRouteUnavailable->value;
        $this->status = 503;
        parent::__construct(sprintf('No topology route is configured for operation "%s".', $operationId));
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: OperationsErrorCode::TopologyRouteUnavailable,
            category: ErrorCategory::Unavailable,
            retryable: false,
            details: [
                'operation_id' => $this->operationId,
            ],
        );
    }
}
