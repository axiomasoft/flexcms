<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;

interface BusTransport
{
    public function dispatch(
        OperationInvocation $invocation,
        ExecutionContext $exec,
        string $route,
        ?string $idempotencyKey = null,
    ): OperationResult;
}
