<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Chatom\Configuration\Internal\Settings\PresenceSettings;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Builds the `cache` presence driver. */
#[Internal]
final class CacheDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): CachePresenceStore
    {
        $settings = $container->make(PresenceSettings::class);
        $cache = $settings->cacheStore !== null
            ? $container->make(CacheFactory::class)->store($settings->cacheStore)
            : $container->make(CacheRepository::class);

        return new CachePresenceStore(cache: $cache);
    }
}
