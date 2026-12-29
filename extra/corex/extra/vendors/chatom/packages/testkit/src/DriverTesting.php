<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\ChatManager;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Testkit\Internal\Plugins\FixtureDriverFactory;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Install a test driver factory through the plugin graph; runtime resolution still checks its contract. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DriverTesting
{
    /** @param  Closure(Container): object  $factory */
    public static function register(Application $app, string $type, string $name, Closure $factory): void
    {
        $factoryClass = FixtureDriverFactory::forType($type);
        FixturePlugins::add($app, __NAMESPACE__, [['driver', [DriverKind::from($type), $name, $factoryClass]]], 'driver');
        $app->instance($factoryClass.':'.$name, $factory);

        if (! $app instanceof \Illuminate\Container\Container) {
            throw new LogicException('Driver fixtures require a Laravel container.');
        }
        self::forgetManager($app);
    }

    private static function forgetManager(\Illuminate\Container\Container $container): void
    {
        $container->forgetInstance(ChatManager::class);
    }
}
