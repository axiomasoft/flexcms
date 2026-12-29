<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/** Only new Record snapshots are obligations; historical hints are never reconstructed. */
#[Internal]
final readonly class RealtimeOutboxFanout implements OutboxConsumer
{
    public function __construct(private DeliveryWriter $deliveries) {}

    public function key(): string
    {
        return 'realtime';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        $snapshots = $record->payload['__broadcast'] ?? [];

        if (! is_array($snapshots)) {
            return false;
        }
        $worked = false;
        foreach ($snapshots as $snapshot) {
            $snapshot = Values::record($snapshot);
            $destination = Values::string($snapshot['driver'] ?? null).':'.(($snapshot['recipient'] ?? null) === null ? 'channel' : 'actor');
            $this->deliveries->stage($space->spaceId(), DeliverySource::event($record->eventId),
                'core.broadcast', $destination, $snapshot);
            $worked = true;
        }

        return $worked;
    }
}
