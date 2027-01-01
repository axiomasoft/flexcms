<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;

/**
 * In-process OperationBus transport wrapping the live OperationInvoker pipeline
 * (DefaultOperationInvoker / IdempotentOperationInvoker). Tracks nested local hops.
 */
final class LocalBusTransport implements BusTransport
{
    private int $localDepth = 0;

    public function __construct(
        private readonly OperationInvoker $invoker,
        private readonly ?BoxControlPlane $box = null,
    ) {}

    public function isNestedHop(): bool
    {
        return $this->localDepth > 0;
    }

    public function dispatch(
        OperationInvocation $invocation,
        ExecutionContext $exec,
        string $route,
        ?string $idempotencyKey = null,
    ): OperationResult {
        $effectiveInvocation = $idempotencyKey !== $invocation->idempotencyKey
            ? new OperationInvocation(
                operation: $invocation->operation,
                context: $invocation->context,
                input: $invocation->input,
                parameters: $invocation->parameters,
                idempotencyKey: $idempotencyKey,
                clientId: $invocation->clientId,
                bulk: $invocation->bulk,
                deadlineMonotonicNs: $invocation->deadlineMonotonicNs,
            )
            : $invocation;

        $this->localDepth++;
        try {
            return $this->box !== null
                ? $this->box->invoke($this->invoker, $effectiveInvocation, $exec)
                : $this->invoker->invoke($effectiveInvocation);
        } finally {
            $this->localDepth--;
        }
    }
}
