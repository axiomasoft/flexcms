<?php

declare(strict_types=1);

namespace Chatom\Realtime\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Transport-agnostic realtime fan-out. Swappable per environment: Null for
 * tests/CI, Echo by default, Redis, or a SaaS WebSocket gateway. A channel is
 * addressed within its space, so equal channel ids of two spaces never share a
 * realtime channel; {@see ChannelNamer} turns the address into a channel name.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BroadcastDriver
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function toUser(ActorRef $actor, string $event, array $payload): void;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void;
}
