<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

use Closure;
use FlexCMS\Outbox\Contracts\RemoteCustodyRequest;
use FlexCMS\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCMS\Wire\Client\WireDeadlineClass;
use FlexCMS\Wire\Client\WireReceipt;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\WireOperation;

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
