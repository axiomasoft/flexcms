<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Internal;

use Flex\Foundation\Config\Data\SettingsOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class SettingsSection implements ConfigSection
{
    public function key(): string
    {
        return 'settings';
    }

    public function settingsClass(): string
    {
        return SettingsOptions::class;
    }

    public function compile(ConfigReader $config): SettingsOptions
    {
        $kid = $config->string('active_kid', 'k1');
        $keys = $config->stringMap('keys', []);
        if ($keys !== [] && ! isset($keys[$kid])) {
            $config->fail('active_kid', 'must identify a configured key');
        }

        return new SettingsOptions($kid, $keys, $config->stringList('env_locked', []));
    }
}
