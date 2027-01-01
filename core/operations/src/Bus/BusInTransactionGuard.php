<?php

declare(strict_types=1);

namespace Flex\Operations\Bus;

use Closure;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Exceptions\BusInTransactionException;
use Illuminate\Database\ConnectionInterface;

/**
 * Location-transparency guard (K04, ADR-003):
 * Rejects OperationBus::dispatch() while any database connection has an open transaction
 * across ALL topologies (classic, modular-box, distributed) with HTTP 409 `bus_in_transaction`.
 *
 * Allowed exceptions:
 * - Any `wire:*` route is ALWAYS rejected inside an open transaction.
 * - Read-only local queries are allowed inside an open transaction.
 * - Nested local hops are allowed (savepoint reuse).
 * - Operations explicitly marked #[AllowInTransaction] are allowed on `local` only
 *   (TopologyCompiler verifies they are local across all profiles).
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

        // Wire routes can NEVER execute inside an open DB transaction.
        if (str_starts_with($route, 'wire:')) {
            throw new BusInTransactionException($operationId, $route, $this->topology);
        }

        // Local read-only queries are safe inside an open transaction.
        if (! $isMutation) {
            return;
        }

        // Explicit #[AllowInTransaction] escape hatch (guaranteed local-only by TopologyCompiler)
        // or nested local hop inside an already-admitted local dispatch.
        if ($allowInTransaction || $isNestedLocalHop) {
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
