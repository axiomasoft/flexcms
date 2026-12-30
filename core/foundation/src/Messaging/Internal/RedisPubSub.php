<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use Closure;
use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Foundation\Messaging\Contracts\PubSub;
use FlexCMS\Foundation\Messaging\Contracts\WorkerRuntime;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Override;
use Packman\Attributes\Internal;

/**
 * Cloud-default driver — `illuminate/redis` PUBLISH/SUBSCRIBE. Never
 * `LISTEN`/`NOTIFY` on the PG connection. Redis PUBLISH/SUBSCRIBE
 * has no message history at all (unlike the database-poll driver's table) —
 * a subscriber that was down misses everything published during the outage,
 * by design of the transport. No durable cursor is possible here — that is
 * out of scope for this driver, the database driver provides it instead.
 *
 * @internal
 */
#[Internal]
final readonly class RedisPubSub implements PubSub
{
    public function __construct(
        private RedisFactory $redis,
        private CoreOptions $options,
        private WorkerRuntime $runtime,
        private ?string $connection = null,
    ) {}

    #[Override]
    public function publish(string $channel, array $payload): void
    {
        $connection = $this->redis->connection($this->connection);
        $connection->command('publish', [$channel, json_encode($payload, JSON_THROW_ON_ERROR)]);
    }

    #[Override]
    public function subscribe(string $channel, Closure $handler): void
    {
        SubscribeGuard::assert(runtime: $this->runtime, octaneWorkerOptIn: $this->options->pubsubOctaneWorkerOptIn, driverClass: self::class);

        $this->redis->connection($this->connection)->subscribe([$channel], function (string $message) use ($handler): void {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
            $handler($payload);
        });
    }
}
