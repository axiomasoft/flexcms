<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Client;

use Closure;
use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Wire\Server\WireCall;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireProtocol;
use Illuminate\Database\ConnectionInterface;

final readonly class WireClient
{
    /**
     * @param  Closure(): iterable<ConnectionInterface>  $activeConnections
     *                                                                       The host supplies all instantiated connections, including tenant and central connections.
     */
    public function __construct(
        private WireProtocol $protocol,
        private WireTransportInterface $transport,
        private Closure $activeConnections,
    ) {}

    #[\NoDiscard]
    public function call(
        WireOperation $operation,
        WireContext $context,
        string $operationId,
        ?string $idempotencyKey,
        string $json,
        ?string $traceparent = null,
        WireDeadlineClass $class = WireDeadlineClass::Standard,
        ?WireDeadlineBudget $budget = null,
        ?WireCall $parent = null,
        ?OperationContext $operationContext = null,
    ): WireReceipt {
        $this->refuseInsideTransaction();

        $budget ??= $operationContext !== null
            ? WireDeadlineBudget::fromOperationContext($operationContext)
            : ($parent->deadline ?? WireDeadlineBudget::start($class->value));
        $outbound = static fn (): int => min(
            $budget->outboundMs($class),
            $parent?->deadline->outboundMs($class) ?? WireDeadlineBudget::MAX_MS,
        );
        $outbound();
        $traceparent ??= $operationContext !== null
            ? $operationContext->traceparent
            : ($parent->traceparent ?? '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
        $request = $this->protocol->request(
            $operation, $context, $operationId, $idempotencyKey, $json, $outbound, $traceparent, $parent,
        );

        $timeoutMs = min((int) $request->header($this->protocol->headers->deadline()), $outbound());

        try {
            $response = $this->transport->send($request, $context->audienceCell, $timeoutMs);
        } catch (WireTransportException $error) {
            return $this->protocol->unknown($request, $error);
        }

        return $this->protocol->verifyResponse($request, $context->audienceCell, $response);
    }

    public function refuseInsideTransaction(): void
    {
        foreach (($this->activeConnections)() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new WireError('bus_in_transaction', 409, 'Wire calls require all database connections to be outside transactions.');
            }
        }
    }
}
