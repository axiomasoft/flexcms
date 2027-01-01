<?php

declare(strict_types=1);

namespace Flex\Operations;

use Closure;
use Flex\Access\Enums\PrincipalKind;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Audit\OperationAuditLogger;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Bus\BusTransport;
use Flex\Operations\Bus\LocalBusTransport;
use Flex\Operations\Bus\OperationRouteResolver;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Exceptions\TopologyRouteUnavailableException;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Sdk\Attributes\AllowInTransaction;
use ReflectionClass;

/**
 * Location-transparent operation bus (K04, ADR-003).
 *
 * Guarantees identical semantics across `local` and `wire:<appSlug>`:
 * - Enforces AiAgent policy restrictions regardless of transport.
 * - Rejects unknown routes with HTTP 503 `topology_route_unavailable`.
 * - Enforces BusInTransactionGuard (HTTP 409 `bus_in_transaction`) across ALL topologies.
 * - Enforces HTTP 422 `missing_idempotency_key` when a required key is absent.
 */
final readonly class OperationBus
{
    public const int MIN_WIRE_RECEIVER_BUDGET_MS = 151;

    /** @var list<string> */
    private const array AI_FORBIDDEN_ACTIONS = [
        'publish',
        'delete',
        'force_delete',
        'manage_roles',
        'manage_secrets',
        'manage_billing',
        'install_extension',
    ];

    private const int MAX_ATTRIBUTE_CACHE_ENTRIES = 512;

    /** @var (Closure(string, string): void)|null */
    private ?Closure $aiPolicyCheck;

    /** @var (Closure(): int)|null */
    private ?Closure $monotonicClockNs;

    /**
     * @param  (Closure(string, string): void)|null  $aiPolicyCheck
     * @param  (Closure(): int)|null  $monotonicClockNs
     */
    public function __construct(
        private OperationRouteResolver $routes,
        private BusTransport $localTransport,
        private ?BusTransport $wireTransport = null,
        private BusInTransactionGuard $transactionGuard = new BusInTransactionGuard,
        ?Closure $aiPolicyCheck = null,
        ?Closure $monotonicClockNs = null,
        private ?OperationAuditLogger $auditLogger = null,
    ) {
        $this->aiPolicyCheck = $aiPolicyCheck;
        $this->monotonicClockNs = $monotonicClockNs;
    }

    public function dispatch(
        OperationInvocation $invocation,
        ExecutionContext $exec,
        ?string $idempotencyKey = null,
    ): OperationResult {
        $operation = $invocation->operation;
        $operationId = $operation->id;

        try {
            $this->enforceAiPolicy($invocation);

            $route = $this->routes->resolve($operationId);
            if ($route === null) {
                throw new TopologyRouteUnavailableException($operationId);
            }

            if ($invocation->deadlineMonotonicNs !== null || $operation->defaultTimeoutMs !== null) {
                $nowNs = $this->monotonicClockNs !== null ? ($this->monotonicClockNs)() : (int) hrtime(true);
                $invocation = $invocation->withDefaultDeadline($nowNs);
                $remainingMs = intdiv(($invocation->deadlineMonotonicNs ?? $nowNs) - $nowNs, 1_000_000);
                if ($remainingMs <= 0 || (str_starts_with($route, 'wire:') && $remainingMs < self::MIN_WIRE_RECEIVER_BUDGET_MS)) {
                    throw new ApiError(
                        errorCode: OperationsErrorCode::DeadlineExceeded,
                        status: 504,
                        message: 'The operation deadline budget is exhausted.',
                    );
                }
            }

            $isMutation = $operation->mode !== OperationMode::Query;
            $allowInTx = $this->routes->isAllowedInTransaction($operationId)
                || self::handlerAllowsInTransaction($operation->handler);
            $isNestedLocalHop = $this->localTransport instanceof LocalBusTransport && $this->localTransport->isNestedHop();

            $this->transactionGuard->assertDispatchAllowed(
                operationId: $operationId,
                route: $route,
                isMutation: $isMutation,
                allowInTransaction: $allowInTx,
                isNestedLocalHop: $isNestedLocalHop,
            );

            $effectiveKey = $idempotencyKey ?? $invocation->idempotencyKey;
            if ($operation->idempotency === IdempotencyRequirement::Required && ($effectiveKey === null || $effectiveKey === '')) {
                throw new ApiError(
                    errorCode: OperationsErrorCode::MissingIdempotencyKey,
                    status: 422,
                    message: sprintf('Operation "%s" requires an idempotency key.', $operationId),
                );
            }

            if ($route === 'local') {
                $result = $this->localTransport->dispatch($invocation, $exec, $route, $effectiveKey);
            } elseif ($this->wireTransport instanceof BusTransport) {
                $result = $this->wireTransport->dispatch($invocation, $exec, $route, $effectiveKey);
            } else {
                throw new TopologyRouteUnavailableException($operationId);
            }
        } catch (ApiError $error) {
            $this->auditLogger?->record($invocation, $exec, 'denied', $error->errorCode);

            throw $error;
        }

        $this->auditLogger?->record($invocation, $exec, 'allowed');

        return $result;
    }

    private function enforceAiPolicy(OperationInvocation $invocation): void
    {
        $principal = $invocation->context->principal();
        $isAiAgent = $principal->principalType() === PrincipalType::Agent
            || (property_exists($principal, 'kind') && $principal->kind === PrincipalKind::AiAgent);

        if (! $isAiAgent) {
            return;
        }

        if ($this->aiPolicyCheck !== null) {
            ($this->aiPolicyCheck)($invocation->operation->id, $invocation->operation->ability);

            return;
        }

        $candidates = [
            strtolower($invocation->operation->id),
            strtolower($invocation->operation->ability),
        ];
        foreach ($candidates as $candidate) {
            foreach (self::AI_FORBIDDEN_ACTIONS as $action) {
                if ($candidate === $action
                    || str_ends_with($candidate, '.'.$action)
                    || str_ends_with($candidate, ':'.$action)
                    || str_contains($candidate, '.'.$action.'.')) {
                    throw new ApiError(
                        errorCode: OperationsErrorCode::Forbidden,
                        status: 403,
                        message: sprintf('AI agents are forbidden from executing action "%s".', $action),
                    );
                }
            }
        }
    }

    public static function clearAttributeCache(): void
    {
        self::handlerAllowsInTransaction('', reset: true);
    }

    private static function handlerAllowsInTransaction(string $handlerClass, bool $reset = false): bool
    {
        /** @var array<string, bool> $cache Process-immutable reflection cache keyed by handler FQCN. */
        static $cache = [];

        if ($reset) {
            $cache = [];

            return false;
        }

        if (array_key_exists($handlerClass, $cache)) {
            return $cache[$handlerClass];
        }

        if (! class_exists($handlerClass)) {
            return false;
        }

        if (count($cache) >= self::MAX_ATTRIBUTE_CACHE_ENTRIES) {
            $cache = [];
        }

        $ref = new ReflectionClass($handlerClass);
        $allowed = $ref->getAttributes(AllowInTransaction::class) !== [];
        $cache[$handlerClass] = $allowed;

        return $allowed;
    }
}
