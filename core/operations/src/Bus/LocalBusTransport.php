<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Database\TenantSqlTransaction;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * In-process OperationBus transport wrapping the live OperationInvoker pipeline
 * (DefaultOperationInvoker / IdempotentOperationInvoker). Tracks nested local hops
 * and applies ModularBox `SET LOCAL ROLE "<prefix>_runtime"` strictly first inside Tx1.
 */
final class LocalBusTransport implements BusTransport
{
    private int $localDepth = 0;

    /**
     * @param  (Closure(): ConnectionInterface)|null  $connection
     * @param  (Closure(OperationInvocation, ExecutionContext): ?ScopeContext)|null  $scopeContextResolver
     * @param  (Closure(Operation): ?string)|null  $moduleRolePrefixResolver
     */
    public function __construct(
        private readonly OperationInvoker $invoker,
        private readonly ?Closure $connection = null,
        private readonly string $topology = 'classic',
        private readonly ?Closure $scopeContextResolver = null,
        private readonly ?Closure $moduleRolePrefixResolver = null,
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
            if ($this->topology === 'modular-box' && $this->connection !== null && $this->scopeContextResolver !== null) {
                $scope = ($this->scopeContextResolver)($effectiveInvocation, $exec);
                if ($scope instanceof ScopeContext) {
                    $rolePrefix = $this->moduleRolePrefixResolver !== null
                        ? ($this->moduleRolePrefixResolver)($effectiveInvocation->operation)
                        : null;
                    $roleSql = self::roleSwitchStatement($rolePrefix);

                    /** @var OperationResult $result */
                    $result = TenantSqlTransaction::run(
                        ($this->connection)(),
                        $scope,
                        function (ConnectionInterface $tx) use ($effectiveInvocation, $roleSql): OperationResult {
                            if ($roleSql !== null) {
                                $tx->statement($roleSql);
                            }

                            return $this->invoker->invoke($effectiveInvocation);
                        },
                        readOnly: $effectiveInvocation->operation->mode === OperationMode::Query,
                    );

                    return $result;
                }
            }

            return $this->invoker->invoke($effectiveInvocation);
        } finally {
            $this->localDepth--;
        }
    }

    private static function roleSwitchStatement(?string $moduleRolePrefix): ?string
    {
        if ($moduleRolePrefix === null) {
            return null;
        }

        if (preg_match('/\A[a-z][a-z0-9_]{0,48}\z/D', $moduleRolePrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid modular-box role prefix "%s".', $moduleRolePrefix));
        }

        return sprintf('SET LOCAL ROLE "%s_runtime"', $moduleRolePrefix);
    }
}
