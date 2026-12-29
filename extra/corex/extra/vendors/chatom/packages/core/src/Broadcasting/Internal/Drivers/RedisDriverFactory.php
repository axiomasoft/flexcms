<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Broadcasting\Internal\Settings\BroadcastingSettings;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Realtime\Contracts\ChannelNamer;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Builds the `redis` broadcasting driver. */
#[Internal]
final class RedisDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): RedisBroadcastDriver
    {
        $settings = $container->make(BroadcastingSettings::class);

        return new RedisBroadcastDriver(
            names: $container->make(ChannelNamer::class),
            connection: $settings->redisConnection,
        );
    }
}
