<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Internal\Settings\HttpSettings;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Internal\InputSpaceSelector;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class HttpSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.http';
    }

    public function settingsClass(): string
    {
        return HttpSettings::class;
    }

    public function compile(ConfigReader $config): HttpSettings
    {
        return new HttpSettings($config->className('space_selector', InputSpaceSelector::class, SpaceSelector::class, doc: 'SpaceSelector class that picks the space of an HTTP request; null keeps the built-in `space` input. An unknown space id answers 404, never the default space.'));
    }
}
