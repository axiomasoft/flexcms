<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Broadcasting\AnonymousEvent;
use Illuminate\Support\Facades\Broadcast;
use Packman\Attributes\Internal;

/**
 * Realtime fan-out over Laravel's broadcasting stack (Echo + Reverb/Pusher/Ably).
 * Each call builds an anonymous {@see AnonymousEvent}
 * via the Broadcast facade, so no per-event classes are needed: the driver just
 * names the channel, the event, and the payload.
 *
 * The bound {@see ChannelNamer} names the channels; the facade prepends
 * `private-`/`presence-`, so we pass the bare logical names (default space):
 *   - toChannel  -> private  `chatom.channel.{channelId}`
 *   - toUser     -> private  `chatom.user.{type}:{id}`
 *   - toPresence -> presence `chatom.channel.{channelId}`
 *
 * Consumers authorize these channels in their own routes/channels.php; chatom
 * never owns the auth callbacks (D-headless). The actual connection (reverb,
 * pusher, redis-via-Echo) is the application's broadcasting config, not ours.
 */
#[Internal]
final readonly class LaravelEchoBroadcastDriver implements BroadcastDriver
{
    public function __construct(
        private ChannelNamer $names,
        private ?string $connection = null,
    ) {}

    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->send(Broadcast::private(channel: $this->names->channel($space, $channelId)), $event, $payload);
    }

    public function toUser(ActorRef $actor, string $event, array $payload): void
    {
        $this->send(Broadcast::private(channel: $this->names->user($actor)), $event, $payload);
    }

    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->send(Broadcast::presence(channel: $this->names->presence($space, $channelId)), $event, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(AnonymousEvent $broadcast, string $event, array $payload): void
    {
        if ($this->connection !== null) {
            $broadcast->via($this->connection);
        }

        $broadcast->as($event)
            ->with($payload)
            ->sendNow();
    }
}
