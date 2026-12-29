<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Carbon\CarbonInterface;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Packman\Attributes\Internal;

/** Contribution registered through the plugin registrar. */
#[Internal]
final readonly class WebhookDeliveryPruner implements RetentionPruner
{
    public function __construct(private WebhookDeliveryPolicy $policy) {}

    public function retentionDays(): int
    {
        return $this->policy->retentionDays;
    }

    public function prune(SpaceDefinitions $spaces, CarbonInterface $cutoff): string
    {
        $count = 0;
        $visited = [];
        foreach ($spaces->all() as $space) {
            $storage = $space->connectionName().':'.$space->table('webhook_deliveries');

            if (isset($visited[$storage])) {
                continue;
            }
            $visited[$storage] = true;
            $count += $this->pruneDeliveries($space, $cutoff);
        }

        return "Pruned {$count} webhook delivery(ies).";
    }

    private function pruneDeliveries(Space $space, CarbonInterface $cutoff): int
    {
        $connection = resolve(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
        $table = $space->table('webhook_deliveries');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $statuses = WebhookDeliveryStatus::values(
            WebhookDeliveryStatus::Delivered,
            WebhookDeliveryStatus::Dead,
            WebhookDeliveryStatus::Suppressed,
        );
        $deleted = 0;

        while (true) {
            $ids = $connection->table($table)
                ->whereIn('status', $statuses)
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(500)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += $connection->table($table)->whereIn('id', $ids)->delete();
        }

        return $deleted;
    }
}
