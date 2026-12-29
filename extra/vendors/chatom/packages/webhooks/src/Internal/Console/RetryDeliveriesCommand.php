<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Packman\Attributes\Internal;

/**
 * Re-arms due webhook retries — the retry tick of the reliable webhook channel. The outbox drain itself is the
 * core `chatom:relay`; run both on a short schedule or as workers. Idempotent, so overlapping ticks never
 * double-deliver.
 *
 * Any non-terminal delivery whose next_retry_at has come due (or whose lease expired) is re-dispatched. This
 * due-retry sweep is the SINGLE owner of retries — DeliverWebhook never self-releases, so retries flow only
 * through this tick. Schedule it withoutOverlapping() so two ticks can't re-arm the same due row at once.
 */
#[Internal]
final class RetryDeliveriesCommand extends Command
{
    protected $signature = 'chatom:webhooks:retry {--limit= : Max due deliveries to re-dispatch this tick}';

    protected $description = 'Re-dispatch due webhook delivery retries';

    public function handle(SpaceDefinitions $spaces, SpaceTransactions $transactions): int
    {
        $retried = 0;
        $visited = [];
        $limit = $this->limit();

        foreach ($spaces->all() as $space) {
            $storage = $space->connectionName().':'.$space->table('webhook_deliveries');

            if (isset($visited[$storage])) {
                continue;
            }

            $visited[$storage] = true;
            $retried += $this->redispatchDueRetries($space, $transactions, $limit - $retried);

            if ($retried >= $limit) {
                break;
            }
        }

        $this->components->info("Re-dispatched {$retried} due retry(ies).");

        return self::SUCCESS;
    }

    /**
     * Re-dispatch deliveries that are pending or have failed and whose backoff
     * window has elapsed (next_retry_at <= now). Terminal deliveries
     * (delivered|dead) are skipped; the job itself is idempotent on re-entry.
     */
    private function redispatchDueRetries(Space $space, SpaceTransactions $transactions, int $limit): int
    {
        $connection = $transactions->connection($space->spaceId());

        if (! $connection->getSchemaBuilder()->hasTable($space->table('webhook_deliveries'))) {
            return 0;
        }

        $now = now();

        // Two disjoint branches in UNION ALL, not one OR: under OR MySQL ranges a single (status, …) index over
        // every leased row (or every ready one) instead of seeking each branch on its own index.
        $expired = WebhookStorage::delivery($space)->newQuery()
            ->select(['id'])
            ->where('status', WebhookDeliveryStatus::Leased->value)
            ->where('lease_expires_at', '<=', $now);
        $due = WebhookStorage::delivery($space)->newQuery()
            ->select(['id'])
            ->tap(static fn (Builder $query) => $query->getQuery()->whereIn('status', WebhookDeliveryStatus::values(WebhookDeliveryStatus::Pending, WebhookDeliveryStatus::Retryable, WebhookDeliveryStatus::Failed)))
            ->where('next_retry_at', '<=', $now)
            ->unionAll($expired)
            ->orderBy('id')
            ->limit(max($limit, 0))
            ->get();

        $spaceId = $space->spaceId();
        $due->each(static function (WebhookDelivery $delivery) use ($spaceId): void {
            Bus::dispatch(new DeliverWebhook(deliveryId: StoredValue::string($delivery->getKey()), space: $spaceId));
        });

        return $due->count();
    }

    private function limit(): int
    {
        $limit = $this->option('limit');

        if (is_numeric($limit) && (int) $limit > 0) {
            return min((int) $limit, 1000);
        }

        return 100;
    }
}
