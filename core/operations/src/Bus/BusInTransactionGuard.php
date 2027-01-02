<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Closure;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Exceptions\BusInTransactionException;
use Illuminate\Database\ConnectionInterface;

/**
 * Rejects mutating OperationBus::dispatch() calls while any database connection has an open
 * transaction across local topologies (classic, modular-box) with HTTP 409 `bus_in_transaction`.
 *
 * Allowed exceptions:
 * - Read-only local queries are allowed inside an open transaction.
 * - Nested local hops are allowed (savepoint reuse).
 * - Operations explicitly marked #[AllowInTransaction] are allowed on local dispatch only.
 */
final readonly class BusInTransactionGuard
{
    /** @var Closure(): iterable<ConnectionInterface> */
    private Closure $activeConnections;

    /**
     * @param  (Closure(): iterable<ConnectionInterface>)|null  $activeConnections
     */
    public function __construct(
        ?Closure $activeConnections = null,
        private RuntimeTopology $topology = RuntimeTopology::Classic,
    ) {
        $this->activeConnections = $activeConnections ?? static fn (): array => [];
    }

    public function assertDispatchAllowed(
        string $operationId,
        string $route,
        bool $isMutation,
        bool $allowInTransaction = false,
        bool $isNestedLocalHop = false,
    ): void {
        if (! $this->hasOpenTransaction()) {
            return;
        }

        if (! $isMutation || $allowInTransaction || $isNestedLocalHop) {
            return;
        }

        throw new BusInTransactionException($operationId, $route, $this->topology);
    }

    public function hasOpenTransaction(): bool
    {
        foreach (($this->activeConnections)() as $connection) {
            if (TransactionState::isOpen($connection)) {
                return true;
            }
        }

        return false;
    }
}
