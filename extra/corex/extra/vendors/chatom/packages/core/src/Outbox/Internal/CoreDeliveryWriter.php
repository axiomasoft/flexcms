<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/** Durable staging only: no handler resolution, transport, queue or filesystem work. */
#[Internal]
final readonly class CoreDeliveryWriter implements DeliveryWriter
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private PluginContributions $contributions,
        private TenantContext $tenants,
    ) {}

    public function stage(SpaceId $space, DeliverySource $source, string $consumerKey, string $destinationKey, array $payload): DeliveryId
    {
        $row = new DeliveryRows($this->transactions, $this->spaces, $this->contributions, $this->tenants)->prepare($space, $source, $consumerKey, $destinationKey, $payload);
        $table = $this->transactions->connection($space)->table(DeliveryStorage::table($this->spaces, $space));

        if ($table->insertOrIgnore($row) === 1) {
            return DeliveryId::from(Values::string($row['delivery_id']));
        }
        $existing = $table->where('source_kind', $source->kind->value)->where('source_id', $source->sourceId)
            ->where('consumer_key', $consumerKey)->where('destination_key', $destinationKey)->lockForUpdate()->first();

        if ($existing === null || ! hash_equals(Values::string($existing->content_hash), Values::string($row['content_hash']))) {
            throw new DeliveryIntentConflict;
        }

        return DeliveryId::from(Values::string($existing->delivery_id));
    }
}
