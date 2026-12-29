<?php

declare(strict_types=1);

namespace Chatom\Internal\Console;

use Chatom\Agents\Contracts\AgentReplyPruner;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * Prunes settled companion plumbing: dispatched outbox rows and terminal
 * (delivered|dead) companion deliveries older than the configured retention
 * window. Pending/failed work and active rows are always kept — only fully
 * settled history is reclaimed. Run on a daily schedule.
 */
#[Internal]
final class PruneCommand extends Command
{
    private const int BATCH_SIZE = 500;

    public function __construct(private readonly SpaceTransactions $transactions)
    {
        parent::__construct();
    }

    protected $signature = 'chatom:prune {--days= : Override the retention window in days}';

    protected $description = 'Prune settled outbox rows and terminal companion deliveries past the retention window';

    public function handle(SpaceDefinitions $spaces, AgentReplyPruner $agentReplyPruner): int
    {
        $cutoff = now()->subDays($this->days());

        $outbox = 0;
        $deliveries = 0;
        $visitedOutbox = [];
        $visitedDeliveries = [];

        foreach ($spaces->all() as $space) {
            $outboxStorage = $space->connectionName().':'.DeliveryStorage::table($spaces, $space->spaceId(), 'outbox');

            if (! isset($visitedOutbox[$outboxStorage])) {
                $visitedOutbox[$outboxStorage] = true;
                $outbox += $this->pruneOutbox(space: $space, cutoff: $cutoff);
            }

            $deliveryStorage = $space->connectionName().':'.DeliveryStorage::table($spaces, $space->spaceId());

            if (! isset($visitedDeliveries[$deliveryStorage])) {
                $visitedDeliveries[$deliveryStorage] = true;
                $deliveries += $this->pruneDeliveries(space: $space, cutoff: $cutoff);
            }
        }
        $protected = $this->protectedReceipts(spaces: $spaces);
        $agentReplies = $agentReplyPruner->prune($cutoff);

        $this->components->info("Pruned {$outbox} outbox row(s) and {$deliveries} delivery row(s). Kept {$protected} idempotency receipt(s).");
        $this->components->info("Pruned {$agentReplies->slots} agent reply slot(s) and {$agentReplies->changes} agent reply change(s).");

        foreach (resolve(PluginContributions::class)->pruners() as $pruner) {
            $this->components->info($pruner->prune($spaces, $cutoff));
        }

        return self::SUCCESS;
    }

    private function pruneOutbox(Space $space, Carbon $cutoff): int
    {
        $spaces = resolve(SpaceDefinitions::class);
        $connection = $this->transactions->connection($space->spaceId());
        $table = DeliveryStorage::table($spaces, $space->spaceId(), 'outbox');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $query = $connection->table($table)
            ->whereIn('status', ['settled', 'fanned', 'dispatched'])
            ->where('created_at', '<', $cutoff);
        $deliveries = DeliveryStorage::table($spaces, $space->spaceId());

        if ($connection->getSchemaBuilder()->hasTable($deliveries)) {
            $query->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from($deliveries)
                ->whereColumn($deliveries.'.source_id', $table.'.event_id')->where('source_kind', 'event')
                ->whereIn('status', ['pending', 'leased', 'dead']));
        }

        $deleted = 0;
        do {
            $ids = (clone $query)->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id')->all();

            if ($ids === []) {
                break;
            }
            $deleted += $connection->table($table)->whereIn('id', $ids)->delete();
        } while (count($ids) === self::BATCH_SIZE);

        return $deleted;
    }

    private function pruneDeliveries(Space $space, Carbon $cutoff): int
    {
        $spaces = resolve(SpaceDefinitions::class);
        $connection = $this->transactions->connection($space->spaceId());
        $table = DeliveryStorage::table($spaces, $space->spaceId());

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $query = $connection->table($table)
            ->whereIn('status', ['succeeded', 'cancelled'])
            ->where('updated_at', '<', $cutoff);

        $deleted = 0;
        do {
            $ids = (clone $query)->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id')->all();

            if ($ids === []) {
                break;
            }
            $deleted += $connection->table($table)->whereIn('id', $ids)->delete();
        } while (count($ids) === self::BATCH_SIZE);

        return $deleted;
    }

    /**
     * has no measured retry horizon, so no receipt row is eligible.
     * `idempotency.ttl` is not this window. In-flight, rolled-back and
     * committed rows, including deleted and purged resources, stay.
     */
    private function protectedReceipts(SpaceDefinitions $spaces): int
    {
        $protected = 0;
        $visited = [];

        foreach ($spaces->all() as $space) {
            $connection = $this->transactions->connection($space->spaceId());
            $table = DeliveryStorage::table($spaces, $space->spaceId(), 'receipts');
            $key = $space->connectionName().':'.$table;

            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;

            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            $sample = $connection->table($table)
                ->select('state')
                ->whereIn('state', ['in_flight', 'committed', 'rolled_back'])
                ->whereIn('retention', ['active', 'resource_deleted', 'resource_purged'])
                ->limit(10000);
            $protected += $connection->query()->fromSub($sample, 'receipt_probe')->count();
        }

        return $protected;
    }

    private function days(): int
    {
        $days = $this->option('days');

        if (is_numeric($days) && (int) $days >= 0) {
            return (int) $days;
        }

        foreach (resolve(PluginContributions::class)->pruners() as $pruner) {
            return $pruner->retentionDays();
        }

        return 30;
    }
}
