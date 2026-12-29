<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class ChannelTypesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom';
    }

    public function settingsClass(): string
    {
        return ChannelTypeRegistry::class;
    }

    public function compile(ConfigReader $config): ChannelTypeRegistry
    {
        return ChannelTypeRegistry::withPresets($config->each('channel_types', static fn (ConfigReader $reader): ChannelTypeDefinition => ChannelTypeDefinition::fromReader($reader), doc: 'Channel type definitions that override or extend the built-in presets, keyed by type name.'));
    }
}
