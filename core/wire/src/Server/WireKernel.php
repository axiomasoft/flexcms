<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use Closure;
use FlexCMS\Kernel\Database\IsolationLevel;
use FlexCMS\Kernel\Database\TenantBindingMismatchException;
use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Kernel\Json\StreamingJsonLexer;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireOutcome;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use FlexCMS\Wire\WireResponse;
use FlexCMS\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use PDOException;
use Throwable;

final readonly class WireKernel
{
    /**
     * @param  Closure(WireCall): ScopeContext  $resolveScope
     *                                                         Use the host's trusted route and binding registry. For Plane 1, resolve the
     *                                                         account's current incarnation here since its database is shared.
     * @param  (Closure(WireCall): void)|null  $afterCommit
     *                                                       A bounded best-effort notification whose delivery is reconciled by the host.
     */
    public function __construct(
        private WireProtocol $protocol,
        private ConnectionInterface $db,
        private WireCommandStore $store,
        private AuthorizerInterface $authorizer,
        private EpochFenceReaderInterface $fence,
        private Closure $resolveScope,
        private ?Closure $afterCommit = null,
    ) {
        if ($store->usesSharedControlDatabase() !== ($protocol->headers->localCell === $protocol->headers->controlPlaneCell)) {
            throw new LogicException('Wire command store plane does not match the receiving cell.');
        }
    }

    /**
     * @param  Closure(WireCall, ConnectionInterface, AuthzSnapshot): WireResult  $handler
     *                                                                                      Domain work in Tx1 must use only the supplied SQL connection. Stage external
     *                                                                                      work durably in Tx1 and dispatch it after commit.
     */
    public function handle(WireRequest $request, WireOperation $operation, Closure $handler): WireResponse
    {
        $this->requireTx0();
        try {
            $call = $this->protocol->verifyRequest($request, $operation);
        } catch (WireError $error) {
            return $this->protocol->rejectRequest($request, $error);
        }

        try {
            $scope = $this->scope($call);

            $result = $this->observeReplay($call, $scope) ?? $this->execute($call, $scope, $handler);
        } catch (TenantBindingMismatchException) {
            $result = $this->protocol->failure(self::invalidBinding(), $call->traceparent);
        } catch (WireError $error) {
            $result = $this->protocol->failure($error, $call->traceparent);
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? null) !== '57014') {
                throw $error;
            }
            $result = $this->protocol->failure(WireDeadlineBudget::exceeded(), $call->traceparent);
        }

        return $this->protocol->response($call, $result);
    }

    private function observeReplay(WireCall $call, ScopeContext $scope): ?WireResult
    {
        if (! $call->operation->mutation) {
            return null;
        }

        $scoped = $scope->withStatementTimeoutMs($call->deadline->statementTimeoutMs());

        return TenantSqlTransaction::readOnly(
            $this->db,
            $scoped,
            fn (ConnectionInterface $db): ?WireResult => $this->store->observeReplay($db, $call),
        );
    }

    /** @param Closure(WireCall, ConnectionInterface, AuthzSnapshot): WireResult $handler */
    private function execute(WireCall $call, ScopeContext $scope, Closure $handler): WireResult
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->requireTx0();
            $call->deadline->statementTimeoutMs();
            if ($attempt !== 0) {
                $scope = $this->scope($call);
            }
            $snapshot = $this->authorizer->authorize($call, $scope);
            $this->requireTx0();
            $timeoutMs = $call->deadline->statementTimeoutMs();

            try {
                $result = $this->runCommand($call, $scope, $snapshot, $timeoutMs, $handler);
            } catch (PolicyEpochDriftException) {
                continue;
            } catch (WireReplayRace $race) {
                return $race->replay;
            }

            if ($call->operation->mutation && ! $result->replayed && $this->afterCommit !== null) {
                try {
                    ($this->afterCommit)($call);
                } catch (Throwable) {
                    // The committed receipt is authoritative even if its wake-up hint is lost.
                }
            }

            return $result;
        }

        throw new WireError('wire.policy_epoch_changed', 409, 'Authorization changed while preparing the command.', true);
    }

    /** @param Closure(WireCall, ConnectionInterface, AuthzSnapshot): WireResult $handler */
    private function runCommand(
        WireCall $call,
        ScopeContext $scope,
        AuthzSnapshot $snapshot,
        int $timeoutMs,
        Closure $handler,
    ): WireResult {
        $scoped = $scope->withStatementTimeoutMs($timeoutMs);

        return TenantSqlTransaction::run($this->db, $scoped, function (ConnectionInterface $db) use ($call, $snapshot, $handler): WireResult {
            if ($call->operation->mutation) {
                $this->store->tryLock($db, $call);
                // A previous writer may have committed between the Tx0 read and this lock.
                $replay = $this->store->observeReplay($db, $call);
                if ($replay !== null) {
                    return $replay;
                }
            }
            $this->verifyFence($db, $call, $snapshot);

            $result = $handler($call, $db, $snapshot);
            if ($result->replayed || $result->outcome !== WireOutcome::Applied) {
                throw new LogicException('A Wire handler must return an applied result or throw to roll back.');
            }
            StreamingJsonLexer::scan(json_encode($result->data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
            $call->deadline->statementTimeoutMs();

            if ($call->operation->mutation) {
                $this->store->remember($db, $call, $result);
            }

            return $result;
        }, IsolationLevel::ReadCommitted);
    }

    private function verifyFence(ConnectionInterface $db, WireCall $call, AuthzSnapshot $snapshot): void
    {
        try {
            $this->fence->assertCurrent($db, $call, $snapshot);
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? null) === 'P0001'
                && is_string($error->errorInfo[2] ?? null)
                && preg_match('/\AERROR:\s+stale_authz_fence(?:\r?\n|\z)/', $error->errorInfo[2]) === 1
            ) {
                throw new PolicyEpochDriftException;
            }

            throw $error;
        }
    }

    private function requireTx0(): void
    {
        if (TransactionState::isOpen($this->db)) {
            throw new WireError('bus_in_transaction', 409, 'Wire calls require all database connections to be outside transactions.');
        }
    }

    private function scope(WireCall $call): ScopeContext
    {
        $scope = ($this->resolveScope)($call);
        $this->requireTx0();
        $claim = $call->context;
        if ($scope->accountId !== $claim->accountId || $scope->incarnation !== $claim->incarnation
            || $scope->scopeId !== $claim->scopeId || $scope->scopeMode !== $claim->scopeMode
            || $scope->actorId !== $claim->actorId || $scope->activeRoleId !== $claim->activeRoleId
            || $scope->activeRoleSlug !== $claim->activeRoleSlug
            || (! $this->store->usesSharedControlDatabase() && $scope->binding?->recoveryGeneration === null)
        ) {
            throw self::invalidBinding();
        }

        return $scope;
    }

    private static function invalidBinding(): WireError
    {
        return new WireError('invalid_tenant_binding', 403, 'Wire context does not match the current tenant binding.');
    }
}
