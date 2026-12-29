<?php

declare(strict_types=1);

namespace Chatom\Events\Internal;

use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

#[Internal]
final readonly class IntegrationEventFanout implements OutboxConsumer
{
    public function __construct(private PluginContributions $plugins, private DeliveryWriter $deliveries) {}

    public function key(): string
    {
        return 'core.integration';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        $metadata = $record->payload['__integration'] ?? null;

        if (! is_array($metadata)) {
            return false;
        }
        $worked = false;
        foreach ($this->plugins->graph()->eventSubscriptions as $subscription) {
            if (! in_array($record->event, $subscription->families, true)) {
                continue;
            }
            $this->deliveries->stage($space->spaceId(), DeliverySource::event($record->eventId),
                $subscription->key, $subscription->key, [
                    'version' => 1, 'destination_revision' => '1',
                    'audience_policy' => $subscription->recipientPolicy->value,
                    'event' => $record->payload,
                ]);
            $worked = true;
        }

        return $worked;
    }
}
