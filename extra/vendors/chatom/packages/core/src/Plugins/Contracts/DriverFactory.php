<?php

declare(strict_types=1);

namespace Chatom\Plugins\Contracts;

use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Storage\Contracts\StorageDriver;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Builds a plugin driver by name (registered with PluginRegistrar::driver()) so the plugin graph stays cacheable.
 * The returned object must be the port of `$kind`; a foreign port fails resolution with a
 * StorageDriverUnavailableException.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DriverFactory
{
    /** @return StorageDriver|PushDriver|SearchDriver|PresenceStore|BroadcastDriver */
    public function make(Container $container, DriverKind $kind, string $name): object;
}
