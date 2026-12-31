<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Operations\Invocation\Contracts\OperationInputAdmission;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Operations\OperationBus;
use Tenant\Enums\IsolationMode;

/**
 * Rebinds OperationInvoker onto OperationBus so callers such as MCP GuardedToolInvoker
 * transparently route through topology resolution, BusInTransactionGuard, and wire:* transports
 * without modifying core/tools (K04).
 */
final readonly class OperationBusInvokerAdapter implements OperationInputAdmission, OperationInvoker
{
    /** @var Closure(OperationInvocation): ExecutionContext */
    private Closure $contextResolver;

    /**
     * @param  (Closure(OperationInvocation): ExecutionContext)|null  $contextResolver
     */
    public function __construct(
        private OperationBus $bus,
        private ?OperationInputAdmission $inputAdmission = null,
        ?Closure $contextResolver = null,
    ) {
        $this->contextResolver = $contextResolver ?? static function (OperationInvocation $invocation): ExecutionContext {
            $identityId = $invocation->context->tenant()->id();
            if ($identityId === '') {
                $identityId = '00000000-0000-7000-8000-000000000000';
            }

            return new ExecutionContext(
                installationId: $identityId,
                tenantId: $identityId,
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension($identityId, 'tenant', $identityId),
                locale: 'en',
                channel: 'operation',
                restoreEpoch: str_repeat('0', 64),
                appId: ExecutionContext::defaultAppIdForInstallation($identityId),
            );
        };
    }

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
