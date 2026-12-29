<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Data\DriverSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class DriversSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.drivers';
    }

    public function settingsClass(): string
    {
        return DriverSettings::class;
    }

    public function compile(ConfigReader $config): DriverSettings
    {
        return new DriverSettings($config->string('broadcast', 'null', pattern: '/^[a-z][a-z0-9_-]*$/', doc: 'Broadcast driver name; null disables realtime broadcasting.'), $config->string('storage', 'null', pattern: '/^[a-z][a-z0-9_-]*$/', doc: 'File storage driver name; null disables binary storage.'), $config->string('push', 'null', pattern: '/^[a-z][a-z0-9_-]*$/', doc: 'Push notification driver name; null disables push.'), $config->string('search', 'null', pattern: '/^[a-z][a-z0-9_-]*$/', doc: 'Search driver name; null disables search.'), $config->string('presence', 'array', pattern: '/^[a-z][a-z0-9_-]*$/', doc: 'Presence store driver name.'));
    }
}
