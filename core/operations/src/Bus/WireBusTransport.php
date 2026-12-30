<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bus;

use Closure;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Operations\Definition\Enums\OperationMode;
use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\Invocation\Data\OperationResult;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Client\WireDeadlineClass;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireOutcome;

/**
 * Cross-cell OperationBus transport backed by FlexCMS\Wire\Client\WireClient.
 * Uses `wire:<appSlug>` route keys (never UUIDs) and shares identical error semantics.
 */
final readonly class WireBusTransport implements BusTransport
{
    /** @var Closure(ExecutionContext, string): WireContext */
    private Closure $contextFactory;

    /**
     * @param  (Closure(ExecutionContext, string): WireContext)|null  $contextFactory
     */
    public function __construct(
        private WireClient $client,
        private WireHeaderConfig $headers,
        ?Closure $contextFactory = null,
    ) {
        $this->contextFactory = $contextFactory ?? fn (ExecutionContext $exec, string $targetAppSlug): WireContext => $this->defaultWireContext($exec, $targetAppSlug);
    }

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
        $key = $idempotencyKey ?? UuidV7::generate();
        $jsonPayload = $invocation->input->canonicalJson === '[]' ? '{}' : $invocation->input->canonicalJson;

        try {
            $receipt = $this->client->call(
                operation: $wireOp,
                context: $wireContext,
                operationId: UuidV7::generate(),
                idempotencyKey: $key,
                json: $jsonPayload,
                class: WireDeadlineClass::Standard,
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

    private function defaultWireContext(ExecutionContext $exec, string $targetAppSlug): WireContext
    {
        return WireContext::fromClaims([
            'issuer_cell' => $this->headers->localCell,
            'audience_cell' => $targetAppSlug,
            'account_id' => $exec->tenantId,
            'incarnation' => str_repeat('0', 128),
            'scope_id' => $exec->scope->scopeId,
            'scope_mode' => ScopeMode::System->value,
            'actor_id' => $exec->tenantId,
            'active_role_id' => null,
            'active_role_slug' => null,
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $this->headers, true);
    }
}
