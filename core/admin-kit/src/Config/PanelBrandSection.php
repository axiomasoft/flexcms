<?php

declare(strict_types=1);

namespace Flex\AdminKit\Config;

use Flex\AdminKit\Data\PanelBrand;
use Flex\Panels\Support\ThemeColorSanitizer;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class PanelBrandSection implements ConfigSection
{
    public function key(): string
    {
        return 'flexcms.brand';
    }

    public function settingsClass(): string
    {
        return PanelBrand::class;
    }

    public function compile(ConfigReader $config): PanelBrand
    {
        $raw = $config->nullableString('color');
        $color = $raw === null ? null : ThemeColorSanitizer::sanitize($raw);
        if ($raw !== null && $color === null) {
            $config->fail('color', 'must be a supported CSS color token');
        }

        return new PanelBrand($config->string('name', 'FlexCMS'), $color);
    }
}
