<?php

declare(strict_types=1);

namespace Flex\Outbox\Intent;

use Closure;
use Flex\Outbox\Contracts\RemoteCustodyRequest;
use Flex\Outbox\Contracts\RemoteCustodyTransportInterface;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Client\WireDeadlineBudget;
use Flex\Wire\Client\WireDeadlineClass;
use Flex\Wire\Client\WireReceipt;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\WireOperation;

/**
 * RemoteCustodyTransportInterface adapter over WireClient enforcing transaction checks
 * and preserving #[\NoDiscard] WireReceipt propagation.
 */
final readonly class WireRemoteCustodyTransport implements RemoteCustodyTransportInterface
{
    /**
     * @param  Closure(RemoteCustodyRequest): WireOperation  $resolveOperation
     * @param  Closure(RemoteCustodyRequest): WireContext  $resolveContext
     */
    public function __construct(
        private WireClient $client,
        private Closure $resolveOperation,
        private Closure $resolveContext,
        private WireDeadlineClass $deadlineClass = WireDeadlineClass::Standard,
    ) {}

    public function dispatch(RemoteCustodyRequest $request): WireReceipt
    {
        $this->client->refuseInsideTransaction();

        $operation = ($this->resolveOperation)($request);
        $context = ($this->resolveContext)($request);
        $budget = WireDeadlineBudget::start($this->deadlineClass->value);

        $receipt = $this->client->call(
            operation: $operation,
            context: $context,
            operationId: $request->operationId,
            idempotencyKey: $request->idempotencyKey,
            json: $request->canonicalPayloadJson,
            traceparent: $request->traceparent,
            class: $this->deadlineClass,
            budget: $budget,
        );

        return $receipt;
    }
}
