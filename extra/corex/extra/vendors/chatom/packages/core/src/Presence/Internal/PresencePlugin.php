<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Presence\Internal\Drivers\CacheDriverFactory;
use Chatom\Presence\Internal\Drivers\RedisDriverFactory;
use Packman\Attributes\Internal;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

/** The presence drivers; core registers it always. Its HTTP endpoints load only through `chatom.route.endpoints`. */
#[Internal]
final class PresencePlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public const string ID = 'chatom.presence';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, requires: ['chatom.core']);
    }

    public function register(PluginRegistrar $registrar): void {}

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            ['slot' => DriverFactory::class, 'id' => 'presence.cache', 'implementation' => CacheDriverFactory::class, 'key' => 'presence.cache'],
            ['slot' => DriverFactory::class, 'id' => 'presence.redis', 'implementation' => RedisDriverFactory::class, 'key' => 'presence.redis'],
        ];
    }
}
