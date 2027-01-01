<?php

declare(strict_types=1);

namespace Flex\Content\Config;

use Flex\Content\Data\PreviewOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class PreviewConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'content';
    }

    public function settingsClass(): string
    {
        return PreviewOptions::class;
    }

    public function compile(ConfigReader $config): PreviewOptions
    {
        return new PreviewOptions($config->nullableString('preview_cache_store'));
    }
}
