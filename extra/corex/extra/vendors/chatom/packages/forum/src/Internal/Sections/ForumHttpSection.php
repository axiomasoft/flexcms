<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Sections;

use Chatom\Forum\Internal\Settings\ForumHttpSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class ForumHttpSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum.http';
    }

    public function settingsClass(): string
    {
        return ForumHttpSettings::class;
    }

    public function compile(ConfigReader $config): ForumHttpSettings
    {
        return new ForumHttpSettings($config->oneOf('profile', 'standard-ui', ['standard-ui', 'headless'], doc: 'standard-ui requires core message/read/reaction endpoints. Explicit headless profile requires host-owned protected post adapters.'));
    }
}
