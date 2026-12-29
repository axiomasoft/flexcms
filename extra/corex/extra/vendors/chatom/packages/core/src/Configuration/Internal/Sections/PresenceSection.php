<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Internal\Settings\PresenceSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class PresenceSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.presence';
    }

    public function settingsClass(): string
    {
        return PresenceSettings::class;
    }

    public function compile(ConfigReader $config): PresenceSettings
    {
        return new PresenceSettings(
            heartbeatTtl: $config->int('heartbeat_ttl', 30, 1, 3600, doc: 'Seconds an actor stays online after a heartbeat.'),
            typingTtl: $config->int('typing_ttl', 5, 1, 600, doc: 'Seconds a typing indicator lives before it expires.'),
            redisConnection: $config->nullableString('redis_connection', null, doc: 'Named Laravel Redis connection used by the redis presence driver; null uses the default Redis connection.'),
            cacheStore: $config->nullableString('cache_store', null, doc: 'Named Laravel cache store used by the cache presence driver; null uses the default cache store.'),
        );
    }
}
