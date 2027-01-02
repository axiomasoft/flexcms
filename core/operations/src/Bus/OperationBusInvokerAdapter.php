<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Contracts\OperationInputAdmission;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Operations\OperationBus;

/**
 * Rebinds OperationInvoker onto OperationBus so callers such as MCP GuardedToolInvoker
 * transparently route through topology resolution, BusInTransactionGuard, and wire:* transports
 * without modifying core/tools (K04).
 */
final readonly class OperationBusInvokerAdapter implements OperationInputAdmission, OperationInvoker
{
    /**
     * @param  Closure(OperationInvocation): ExecutionContext  $contextResolver
     */
    public function __construct(
        private OperationBus $bus,
        private Closure $contextResolver,
        private ?OperationInputAdmission $inputAdmission = null,
    ) {}

    public function bus(): OperationBus
    {
        return $this->bus;
    }

    public function invoke(OperationInvocation $invocation): OperationResult
    {
        $exec = ($this->contextResolver)($invocation);

        return $this->bus->dispatch($invocation, $exec, $invocation->idempotencyKey);
    }

    public function assertInput(OperationInvocation $invocation): void
    {
        $this->inputAdmission?->assertInput($invocation);
    }
}
