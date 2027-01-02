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
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Sdk\Attributes\AllowInTransaction;
use ReflectionClass;

/**
 * Local operation bus for classic and modular-box topologies (ADR-013):
 * - Enforces AiAgent policy restrictions.
 * - Enforces deadline budgets (HTTP 504 `operations.deadline_exceeded`).
 * - Enforces BusInTransactionGuard (HTTP 409 `bus_in_transaction`).
 * - Enforces HTTP 422 `missing_idempotency_key` when a required key is absent.
 */
final readonly class OperationBus
{
    /** @var list<string> */
    public const array AI_FORBIDDEN_ACTIONS = [
        'publish',
        'delete',
        'force_delete',
        'manage_roles',
        'manage_secrets',
        'manage_billing',
        'install_extension',
    ];

    private const int MAX_ATTRIBUTE_CACHE_ENTRIES = 512;

    /** @var (Closure(): int)|null */
    private ?Closure $monotonicClockNs;

    /**
     * @param  (Closure(): int)|null  $monotonicClockNs
     */
    public function __construct(
        private BusTransport $localTransport,
        private BusInTransactionGuard $transactionGuard = new BusInTransactionGuard,
        ?Closure $monotonicClockNs = null,
        private ?OperationAuditLogger $auditLogger = null,
    ) {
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

            if ($invocation->deadlineMonotonicNs !== null || $operation->defaultTimeoutMs !== null) {
                $nowNs = $this->monotonicClockNs !== null ? ($this->monotonicClockNs)() : (int) hrtime(true);
                $invocation = $invocation->withDefaultDeadline($nowNs);
                $remainingMs = intdiv(($invocation->deadlineMonotonicNs ?? $nowNs) - $nowNs, 1_000_000);
                if ($remainingMs <= 0) {
                    throw new ApiError(
                        errorCode: OperationsErrorCode::DeadlineExceeded,
                        status: 504,
                        message: 'The operation deadline budget is exhausted.',
                    );
                }
            }

            $isMutation = $operation->mode !== OperationMode::Query;
            $allowInTx = self::handlerAllowsInTransaction($operation->handler);
            $isNestedLocalHop = $this->localTransport instanceof LocalBusTransport && $this->localTransport->isNestedHop();

            $this->transactionGuard->assertDispatchAllowed(
                operationId: $operationId,
                route: 'local',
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

            $result = $this->localTransport->dispatch($invocation, $exec, 'local', $effectiveKey);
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
