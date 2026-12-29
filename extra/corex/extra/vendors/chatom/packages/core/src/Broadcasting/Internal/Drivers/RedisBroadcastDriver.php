<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Packman\Attributes\Internal;

/**
 * Realtime fan-out by publishing to Redis pub/sub. A WebSocket gateway
 * (laravel-echo-server, soketi, a custom subscriber) listens on these channels
 * and pushes to clients — chatom only publishes, it owns no socket layer.
 *
 * The message format mirrors what Laravel's RedisBroadcaster emits, so an
 * existing Echo + redis subscriber understands chatom events without extra
 * glue: a JSON envelope of { event, data } published to the channel name.
 *
 * Channel naming matches {@see LaravelEchoBroadcastDriver} (the bound
 * {@see ChannelNamer} plus `private-`/`presence-` prefixes) so the two broadcast
 * drivers are interchangeable behind the same Echo client.
 */
#[Internal]
final readonly class RedisBroadcastDriver implements BroadcastDriver
{
    public function __construct(
        private ChannelNamer $names,
        private ?string $connection = null,
    ) {}

    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->publish(channel: 'private-'.$this->names->channel($space, $channelId), event: $event, payload: $payload);
    }

    public function toUser(ActorRef $actor, string $event, array $payload): void
    {
        $this->publish(channel: 'private-'.$this->names->user($actor), event: $event, payload: $payload);
    }

    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->publish(channel: 'presence-'.$this->names->presence($space, $channelId), event: $event, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function publish(string $channel, string $event, array $payload): void
    {
        // As in Laravel's RedisBroadcaster, channel names are Lua arguments, not
        // Redis keys: phpredis OPT_PREFIX must never rewrite the Echo destination.
        $connection = $this->redisConnection();
        $script = 'return redis.call("publish", ARGV[1], ARGV[2])';
        $body = json_encode(['event' => $event, 'data' => $payload], JSON_THROW_ON_ERROR);
        // command() speaks to the client directly; phpredis and Predis have
        // different EVAL calling conventions. Both pass names only as ARGV.
        $connection->command('eval', $connection instanceof PhpRedisConnection
            ? [$script, [$channel, $body], 0] : [$script, 0, $channel, $body]);
    }

    private function redisConnection(): Connection
    {
        return resolve(Factory::class)->connection($this->connection);
    }
}
