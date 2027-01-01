<?php

declare(strict_types=1);

namespace Flex\Operations\Exceptions;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Packman\Errors\Contracts\DescribesError;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Raised across ALL topologies (classic, modular-box, distributed) when
 * OperationBus::dispatch() is invoked inside an open database transaction (K04, ADR-003).
 */
final class BusInTransactionException extends CodedException implements DescribesError
{
    public readonly string $errorCode;

    public readonly int $status;

    public function __construct(
        public readonly string $operationId,
        public readonly string $route,
        public readonly RuntimeTopology $topology = RuntimeTopology::Classic,
    ) {
        $this->errorCode = OperationsErrorCode::BusInTransaction->value;
        $this->status = 409;
        parent::__construct(sprintf(
            'Operation "%s" cannot be dispatched inside an open database transaction on route "%s".',
            $operationId,
            $route,
        ));
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: OperationsErrorCode::BusInTransaction,
            category: ErrorCategory::Conflict,
            retryable: false,
            details: [
                'operation_id' => $this->operationId,
                'route' => $this->route,
                'topology' => $this->topology->value,
            ],
        );
    }
}
