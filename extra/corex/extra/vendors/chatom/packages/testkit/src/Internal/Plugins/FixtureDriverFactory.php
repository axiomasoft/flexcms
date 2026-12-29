<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Plugins;

use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Storage\Contracts\StorageDriver;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** @internal Container-bound test factories stay separate for each driver type and name. */
#[Internal]
abstract class FixtureDriverFactory implements DriverFactory
{
    /** @return class-string<self> */
    public static function forType(string $type): string
    {
        return match ($type) {
            'broadcast' => BroadcastFixtureFactory::class,
            'storage' => StorageFixtureFactory::class,
            'push' => PushFixtureFactory::class,
            'search' => SearchFixtureFactory::class,
            'presence' => PresenceFixtureFactory::class,
            default => throw new InvalidArgumentException("Unknown chatom driver type [{$type}]."),
        };
    }

    public function make(Container $container, DriverKind $kind, string $name): object
    {
        $factory = $container->make(static::class.':'.$name);

        if (! is_callable($factory)) {
            throw new InvalidArgumentException('Fixture driver factory must be callable.');
        }
        $driver = $factory($container);

        if (! $driver instanceof StorageDriver
            && ! $driver instanceof SearchDriver
            && ! $driver instanceof PushDriver
            && ! $driver instanceof BroadcastDriver
            && ! $driver instanceof PresenceStore) {
            throw new InvalidArgumentException('Fixture factory returned an invalid driver.');
        }

        return $driver;
    }
}
