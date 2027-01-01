<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Discovery;

use Flex\Foundation\Modules\Data\ModuleDiscoveryOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class ModuleDiscoverySection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-modules';
    }

    public function settingsClass(): string
    {
        return ModuleDiscoveryOptions::class;
    }

    public function compile(ConfigReader $config): ModuleDiscoveryOptions
    {
        $prefixes = $config->stringList('official_prefixes', ModuleDiscoveryOptions::OFFICIAL_PREFIXES);
        foreach ($prefixes as $prefix) {
            if ($prefix === '' || trim($prefix) !== $prefix) {
                $config->fail('official_prefixes', 'must contain non-empty prefixes without surrounding whitespace');
            }
        }

        return new ModuleDiscoveryOptions($prefixes);
    }
}
