<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Sections;

use Chatom\Broadcasting\Internal\Settings\BroadcastingSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class BroadcastingSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.broadcasting';
    }

    public function settingsClass(): string
    {
        return BroadcastingSettings::class;
    }

    public function compile(ConfigReader $config): BroadcastingSettings
    {
        return new BroadcastingSettings(
            maxPayloadBytes: $config->int('max_payload_bytes', BroadcastingSettings::DEFAULT_MAX_PAYLOAD_BYTES, 1024, 1_048_576, doc: 'Largest serialized realtime envelope in bytes; message.created and message.updated drop content, then body, and set partial when they exceed it.'),
            redisConnection: $config->nullableString('redis_connection', null, doc: 'Named Laravel Redis connection used by the redis broadcast driver; null uses the default Redis connection.'),
            echoConnection: $config->nullableString('echo_connection', null, doc: 'Named Laravel broadcasting connection passed to ->via() by the echo broadcast driver; null uses the default broadcasting connection.'),
        );
    }
}
