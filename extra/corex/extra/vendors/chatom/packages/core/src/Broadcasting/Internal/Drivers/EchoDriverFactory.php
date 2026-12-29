<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Broadcasting\Internal\Settings\BroadcastingSettings;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Realtime\Contracts\ChannelNamer;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Builds the `echo` broadcasting driver. */
#[Internal]
final class EchoDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): LaravelEchoBroadcastDriver
    {
        $settings = $container->make(BroadcastingSettings::class);

        return new LaravelEchoBroadcastDriver(
            names: $container->make(ChannelNamer::class),
            connection: $settings->echoConnection,
        );
    }
}
