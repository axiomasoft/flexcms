<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Drivers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

/**
 * No-op realtime transport. Swallows every fan-out so the domain runs without a
 * WebSocket gateway — used in tests, CI, and "no realtime" deployments. Unlike
 * storage, broadcasting is best-effort by design, so silence is correct here.
 */
#[Internal]
final class NullBroadcastDriver implements BroadcastDriver
{
    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        // Intentionally no-op: no realtime transport configured.
    }

    public function toUser(ActorRef $actor, string $event, array $payload): void
    {
        // Intentionally no-op: no realtime transport configured.
    }

    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        // Intentionally no-op: no realtime transport configured.
    }
}
