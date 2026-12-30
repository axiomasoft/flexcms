<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bus;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\Invocation\Data\OperationResult;

interface BusTransport
{
    public function dispatch(
        OperationInvocation $invocation,
        ExecutionContext $exec,
        string $route,
        ?string $idempotencyKey = null,
    ): OperationResult;
}
