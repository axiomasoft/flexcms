<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Chatom\Configuration\Internal\Settings\PresenceSettings;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Packman\Attributes\Internal;

/** Builds the `redis` presence driver. */
#[Internal]
final class RedisDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): RedisPresenceStore
    {
        $settings = $container->make(PresenceSettings::class);

        return new RedisPresenceStore(
            redis: $container->make(RedisFactory::class),
            connection: $settings->redisConnection,
        );
    }
}
