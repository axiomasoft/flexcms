<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Database\CrossModuleTransactionException;
use Flex\Kernel\Database\IsolationLevel;
use Flex\Kernel\Database\TenantContextSwitchException;
use Flex\Kernel\Database\TenantSqlTransaction;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Exceptions\TopologyRouteUnavailableException;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Illuminate\Database\ConnectionInterface;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/** Owns the SQL boundary for a modular-box dispatch. The host supplies the admitted physical scope. */
final class BoxControlPlane
{
    private ?string $activeRole = null;

    /**
     * @param  Closure(): ConnectionInterface  $connection
     * @param  Closure(): ?ScopeContext  $currentScope
     */
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly Closure $connection,
        private readonly Closure $currentScope,
    ) {}

    public function invoke(OperationInvoker $invoker, OperationInvocation $invocation, ExecutionContext $execution): OperationResult
    {
        $scope = ($this->currentScope)();
        if ($scope === null || $scope->binding === null) {
            throw new TopologyRouteUnavailableException($invocation->operation->id);
        }
        if ($scope->accountId !== $execution->tenantId
            || $scope->accountId !== $invocation->context->tenant()->id()
            || $scope->scopeId !== $execution->scope->scopeId
            || $scope->actorId !== $invocation->context->principal()->principalId()
            || $scope->scopeMode->isSystem()) {
            throw new TenantContextSwitchException('The operation does not match the admitted modular-box scope.');
        }

        // Only a compiled module can select its runtime role. Request parameters never supply identifiers.
        $prefix = $this->modules->get($invocation->operation->module)->tablePrefix;
        if ($prefix === null || preg_match('/\A[a-z][a-z0-9_]{0,48}\z/D', $prefix) !== 1) {
            throw new TopologyRouteUnavailableException($invocation->operation->id);
        }
        $role = $prefix.'_runtime';
        $previousRole = $this->activeRole;
        if ($previousRole !== null && $previousRole !== $role) {
            // PostgreSQL RELEASE SAVEPOINT preserves SET LOCAL ROLE in the parent transaction.
            throw new CrossModuleTransactionException('Cannot switch modular-box SQL roles inside an operation.');
        }

        $connection = ($this->connection)();
        if ($previousRole === null && TransactionState::isOpen($connection)) {
            throw new CrossModuleTransactionException('Cannot introduce a module role into an existing transaction.');
        }

        $readOnly = $invocation->operation->mode === OperationMode::Query;
        $this->activeRole = $role;
        try {
            return TenantSqlTransaction::run(
                $connection,
                $scope,
                static function (ConnectionInterface $tx) use ($invoker, $invocation, $role): OperationResult {
                    // Binding and GUCs are verified before giving the handler its restricted role.
                    $tx->statement('SET LOCAL ROLE "'.$role.'"');

                    return $invoker->invoke($invocation);
                },
                // Queries share one consistent snapshot. Writers recheck permissions against the latest committed grants.
                isolation: $readOnly ? IsolationLevel::RepeatableRead : IsolationLevel::ReadCommitted,
                readOnly: $readOnly,
            );
        } finally {
            $this->activeRole = $previousRole;
        }
    }
}
