<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Internal\Drivers\NullSearchDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Internal\Drivers\ArrayPresenceStore;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
use Chatom\Storage\Internal\Drivers\NullStorageDriver;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Driver registry for chatom's swappable infrastructure, following
 * the Laravel Manager pattern used by Cache/Queue: a config-keyed name resolves
 * to a registered factory, and resolved instances are cached per type+name.
 *
 * Built-ins are the infrastructure-free defaults: null transports and the
 * in-memory presence store. Companion packages register echo, redis, flysystem,
 * database search, and cache presence via PluginRegistrar::driver(). Resolving an unknown or
 * not-yet-registered name fails fast with a clear exception rather than
 * silently falling back — config flags mean what they say.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ChatManager
{
    private const array TYPE_CONTRACTS = [
        'broadcast' => BroadcastDriver::class,
        'storage' => StorageDriver::class,
        'push' => PushDriver::class,
        'search' => SearchDriver::class,
        'presence' => PresenceStore::class,
    ];

    private const array BUILTINS = [
        'broadcast' => ['null' => NullBroadcastDriver::class],
        'storage' => ['null' => NullStorageDriver::class],
        'push' => ['null' => NullPushDriver::class],
        'search' => ['null' => NullSearchDriver::class],
        'presence' => ['array' => ArrayPresenceStore::class],
    ];

    /**
     * Resolved drivers for the current request or job, indexed by type then driver name.
     *
     * @var array<string, array<string, object>>
     */
    private array $resolved = [];

    public function __construct(
        private readonly DriverSettings $drivers,
        private readonly Container $container,
    ) {}

    public function broadcastDriver(?string $name = null): BroadcastDriver
    {
        /** @var BroadcastDriver $driver */
        $driver = $this->resolve(kind: DriverKind::Broadcast, name: $name);

        return $driver;
    }

    public function storageDriver(?string $name = null): StorageDriver
    {
        /** @var StorageDriver $driver */
        $driver = $this->resolve(kind: DriverKind::Storage, name: $name);

        return $driver;
    }

    public function pushDriver(?string $name = null): PushDriver
    {
        /** @var PushDriver $driver */
        $driver = $this->resolve(kind: DriverKind::Push, name: $name);

        return $driver;
    }

    public function searchDriver(?string $name = null): SearchDriver
    {
        /** @var SearchDriver $driver */
        $driver = $this->resolve(kind: DriverKind::Search, name: $name);

        return $driver;
    }

    public function presenceStore(?string $name = null): PresenceStore
    {
        /** @var PresenceStore $store */
        $store = $this->resolve(kind: DriverKind::Presence, name: $name);

        return $store;
    }

    private function matchesContract(object $driver, string $contract): bool
    {
        return $driver instanceof $contract;
    }

    private function resolve(DriverKind $kind, ?string $name): object
    {
        $type = $kind->value;
        $name ??= $this->configuredName(kind: $kind);

        if (isset($this->resolved[$type][$name])) {
            return $this->resolved[$type][$name];
        }

        $plugin = $this->pluginFactory(kind: $kind, name: $name);

        if ($plugin !== null) {
            $driver = Values::makeAs($this->container, $plugin, DriverFactory::class)->make($this->container, $kind, $name);
            $contract = self::TYPE_CONTRACTS[$type];

            if (! $this->matchesContract($driver, $contract)) {
                throw StorageDriverUnavailableException::forMessage("Chatom [{$type}] driver [{$name}] from {$plugin} does not implement {$contract}.", ['kind' => $type, 'driver' => $name]);
            }

            return $this->resolved[$type][$name] = $driver;
        }

        if (! isset(self::BUILTINS[$type][$name])) {
            throw new InvalidArgumentException(
                "Chatom [{$type}] driver [{$name}] is not registered. ".
                'Available: '.$this->availableNames(type: $type).'. '.
                "Register it via PluginRegistrar::driver() or fix chatom.drivers.{$type}.",
            );
        }

        return $this->resolved[$type][$name] = new (self::BUILTINS[$type][$name]);
    }

    /**
     * A plugin driver (PluginRegistrar::driver()) is resolved through its declared factory.
     *
     * @return class-string<DriverFactory>|null
     */
    private function pluginFactory(DriverKind $kind, string $name): ?string
    {
        if (! $this->container->bound(RuntimeDefinitions::class)) {
            return null;
        }

        /** @var class-string<DriverFactory>|null */
        return $this->container->make(RuntimeDefinitions::class)->plugins->driver($kind->value, $name);
    }

    private function configuredName(DriverKind $kind): string
    {
        $type = $kind->value;
        $name = $this->drivers->for($type);

        if ($name === '') {
            throw new InvalidArgumentException(
                "No chatom [{$type}] driver configured. Set chatom.drivers.{$type} to one of: ".
                $this->availableNames(type: $type).'.',
            );
        }

        return $name;
    }

    private function availableNames(string $type): string
    {
        $plugins = $this->container->bound(RuntimeDefinitions::class)
            ? array_keys($this->container->make(RuntimeDefinitions::class)->plugins->drivers[$type] ?? [])
            : [];
        $names = array_values(array_unique([...array_keys(self::BUILTINS[$type] ?? []), ...$plugins]));

        return $names === [] ? '(none)' : implode(', ', $names);
    }
}
