<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Internal\Settings\SpaceProviders;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class SpacesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom';
    }

    public function settingsClass(): string
    {
        return SpaceProviders::class;
    }

    public function compile(ConfigReader $config): SpaceProviders
    {
        return new SpaceProviders($config->className('default_space', DefaultSpaceProvider::class, ChatSpaceProvider::class, doc: 'ChatSpaceProvider of the default space; null keeps the built-in provider.'), $config->classList('spaces', [], ChatSpaceProvider::class, doc: 'Additional ChatSpaceProvider classes to register.'));
    }
}
