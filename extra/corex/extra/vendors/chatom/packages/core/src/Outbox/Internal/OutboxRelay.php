<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Services\ConnectionWork;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * Wakes delivery rows that the domain transaction already fanned out, and
 * finishes any still-open intent on the space connection before enqueue.
 *
 * Claim and destination inserts commit together. Jobs run only after commit.
 * SKIP LOCKED on PostgreSQL keeps workers from blocking; it is not an order.
 */
#[Internal]
final class OutboxRelay
{
    /** @var array<string, true> */
    private array $readyTables = [];

    public function __construct(
        private readonly SpaceTransactions $transactions,
        private readonly SpaceDefinitions $spaces,
        private readonly CoreOutboxWriter $writer,
        private readonly DeliveryRelay $deliveries,
        private readonly RelayTenant $tenants,
        private readonly RelayHeartbeat $heartbeat,
    ) {}

    public function process(int $limit = 100, bool $explicitMode = false): int
    {
        $tenant = $this->tenants->current();
        $owners = [];
        foreach ($this->spaces->all() as $candidate) {
            $key = $candidate->connectionName().':'.DeliveryStorage::table($this->spaces, $candidate->spaceId(), 'outbox');
            $owners[$key] ??= $candidate;
        }
        $owners = array_values($owners);
        $processed = $this->processOwners($owners, $limit, 'events');
        $this->processOwners($owners, $limit, 'deliveries');

        // Coverage records the initialized scheduler run, including owners awaiting their fair turn.
        foreach ($this->spaces->all() as $space) {
            $this->tenants->verify($tenant);
            $this->heartbeat->record($space, $explicitMode);
        }

        return $processed;
    }

    /** @param list<Space> $owners */
    private function processOwners(array $owners, int $limit, string $kind): int
    {
        $tenant = $this->tenants->current();
        $processed = 0;
        $spaces = $this->heartbeat->rotate($owners, $kind);
        $quantum = max(1, (int) ceil(max(1, $limit) / max(1, count($spaces))));
        foreach ($spaces as $space) {
            if ($processed >= $limit) {
                break;
            }
            $this->tenants->verify($tenant);
            $batch = min($quantum, $limit - $processed);
            $processed += $kind === 'events'
                ? $this->processSpace(space: $space, limit: $batch)
                : $this->deliveries->processSpace($space->spaceId(), $batch, allOrigins: true);
            $this->tenants->verify($tenant);
            $this->heartbeat->advance($space, $kind);
        }

        return $processed;
    }

    private function processSpace(Space $space, int $limit): int
    {
        $connection = $this->transactions->connection($space->spaceId());
        $table = DeliveryStorage::table($this->spaces, $space->spaceId(), 'outbox');
        $tableKey = ($connection->getName() ?? '').':'.$table;

        if (! isset($this->readyTables[$tableKey])) {
            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                return 0;
            }
            $this->readyTables[$tableKey] = true;
        }

        $origins = $this->heartbeat->origins($space, 'events');
        $claimed = ConnectionWork::run($connection, function () use ($connection, $table, $limit, $origins): array {
            $query = $connection->table($table)
                ->whereIn('status', OutboxRowStatus::values(OutboxRowStatus::Pending, OutboxRowStatus::Open))
                ->where('available_at', '<=', DeliveryClock::now($connection))
                ->limit($limit);
            $query->whereIn('space', $origins);
            if (count($origins) > 1) {
                $query->orderByRaw('CASE WHEN space = ? THEN 0 ELSE 1 END', [$origins[0]]);
            }
            $query->oldest('available_at')->orderBy('id');

            if (in_array($connection->getDriverName(), ['pgsql', 'mysql'], true)) {
                $query->lock('FOR UPDATE SKIP LOCKED');
            } else {
                $query->lockForUpdate();
            }

            $rows = $query->get();
            $jobs = [];

            foreach ($rows as $row) {
                $jobs[Values::string($row->event_id)] = $this->writer->completeLocked(
                    space: $this->spaces->get(SpaceId::from(Values::string($row->space))),
                    row: Values::record((array) $row),
                );
            }

            return $jobs;
        }, attempts: 3);

        return count($claimed);
    }
}
