<?php

declare(strict_types=1);

namespace Chatom\Outbox;

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Data\OutboxStageResult;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Stages and consumes events atomically on the space connection. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface OutboxWriter extends OutboundEventSink
{
    /** Age of the oldest due event in this originating space; aliases share storage, not backlog attribution. */
    public function pendingAgeSeconds(SpaceId $space): float;

    /** @param array<string, mixed> $payload */
    public function stage(Space $space, string $event, string $eventId, array $payload, ?string $topic = null): OutboxStageResult;
}
