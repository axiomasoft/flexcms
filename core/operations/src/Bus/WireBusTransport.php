<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Kernel\Database\TenantContextSwitchException;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Client\WireDeadlineBudget;
use Flex\Wire\Client\WireDeadlineClass;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\WireError;
use Flex\Wire\WireOperation;
use Flex\Wire\WireOutcome;

/**
 * Cross-cell OperationBus transport backed by Flex\Wire\Client\WireClient.
 * Uses `wire:<appSlug>` route keys (never UUIDs) and shares identical error semantics.
 */
final readonly class WireBusTransport implements BusTransport
{
    /**
     * Only the host knows the admitted account incarnation, role and authorization epochs.
     *
     * @param  Closure(ExecutionContext, string): WireContext  $contextFactory
     */
    public function __construct(
        private WireClient $client,
        private WireHeaderConfig $headers,
        private Closure $contextFactory,
    ) {}

    public function dispatch(
        OperationInvocation $invocation,
        ExecutionContext $exec,
        string $route,
        ?string $idempotencyKey = null,
    ): OperationResult {
        $targetAppSlug = str_starts_with($route, 'wire:') ? substr($route, 5) : $route;
        $operation = $invocation->operation;
        $isMutation = $operation->mode !== OperationMode::Query;

        $wireOp = new WireOperation(
            name: $operation->id,
            method: strtoupper($operation->method),
            path: '/internal/v1/'.ltrim($operation->path, '/'),
            mutation: $isMutation,
            accountLevel: true,
        );

        $wireContext = ($this->contextFactory)($exec, $targetAppSlug);
        if ($wireContext->issuerCell !== $this->headers->localCell
            || $wireContext->audienceCell !== $targetAppSlug
            || $wireContext->accountId !== $exec->tenantId
            || $wireContext->accountId !== $invocation->context->tenant()->id()
            || $wireContext->actorId !== $invocation->context->principal()->principalId()
            || (! $wireContext->scopeMode->isSystem() && $wireContext->scopeId !== $exec->scope->scopeId)) {
            throw new TenantContextSwitchException('The operation does not match the admitted Wire identity.');
        }

        $key = $idempotencyKey ?? UuidV7::generate();
        $jsonPayload = $invocation->input->canonicalJson === '[]' ? '{}' : $invocation->input->canonicalJson;

        $budget = $invocation->deadlineMonotonicNs !== null
            ? WireDeadlineBudget::fromDeadlineNs($invocation->deadlineMonotonicNs)
            : null;

        try {
            $receipt = $this->client->call(
                operation: $wireOp,
                context: $wireContext,
                operationId: UuidV7::generate(),
                idempotencyKey: $key,
                json: $jsonPayload,
                class: WireDeadlineClass::Standard,
                budget: $budget,
            );
        } catch (WireError $error) {
            throw new ApiError(
                errorCode: OperationsErrorCode::RequestRejected,
                status: $error->status >= 400 && $error->status <= 599 ? $error->status : 502,
                message: $error->getMessage(),
                details: JsonDocuments::capture([
                    'wire_error_code' => $error->errorCode,
                    'route' => $route,
                ]),
            );
        }

        $result = $receipt->result;
        if ($result->outcome === WireOutcome::NotApplied) {
            $problem = $result->problem;
            $rawMessage = $problem->detail ?? ($problem->title ?? null);
            $rawCode = $problem->code ?? ($problem->error_code ?? null);

            throw new ApiError(
                errorCode: OperationsErrorCode::RequestRejected,
                status: $result->status >= 400 && $result->status <= 599 ? $result->status : 422,
                message: is_string($rawMessage) && $rawMessage !== '' ? $rawMessage : 'Remote wire operation rejected.',
                details: JsonDocuments::capture([
                    'wire_error_code' => is_string($rawCode) && $rawCode !== '' ? $rawCode : 'wire_rejected',
                    'route' => $route,
                ]),
            );
        }

        if ($result->outcome === WireOutcome::Unknown) {
            throw new ApiError(
                errorCode: OperationsErrorCode::ReconciliationRequired,
                status: 409,
                message: 'Remote wire operation outcome is unknown and requires reconciliation.',
                details: JsonDocuments::capture([
                    'route' => $route,
                    'operation_id' => $receipt->operationId,
                ]),
            );
        }

        $decoded = $result->data === null ? [] : (array) $result->data;

        return new OperationResult(
            data: JsonDocuments::capture($decoded),
            replayed: $receipt->replayed,
            metadata: JsonDocuments::capture([
                'transport' => 'wire',
                'route' => $route,
                'operation_id' => $receipt->operationId,
            ]),
        );
    }
}
