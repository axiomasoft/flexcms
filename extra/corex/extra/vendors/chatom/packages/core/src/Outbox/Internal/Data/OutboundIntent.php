<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Data;

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/** Stages a core event through the optional delivery contract. */
#[Internal]
final class OutboundIntent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function stage(Space $space, OutboxEvent $event, string $eventId, array $payload, ?string $topic = null, ?int $resourceRevision = null, ?int $channelPosition = null): void
    {
        $payload['event_id'] = $eventId;

        if ($topic !== null) {
            $payload['channel_id'] ??= $topic;
        }

        if ($resourceRevision !== null) {
            $payload['__resource_revision'] = $resourceRevision;
        }

        if ($channelPosition !== null) {
            $payload['__channel_position'] = $channelPosition;
        }

        resolve(OutboundEventSink::class)->dispatch($event, $payload, $space->getId());
    }
}
