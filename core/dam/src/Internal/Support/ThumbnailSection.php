<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Support;

use Flex\Dam\Data\ConversionProfile;
use Flex\Dam\Data\ImageLimits;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

/** @internal */
#[Internal]
final class ThumbnailSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-media.conversion.thumbnail';
    }

    public function settingsClass(): string
    {
        return ConversionProfile::class;
    }

    public function compile(ConfigReader $config): ConversionProfile
    {
        return new ConversionProfile(
            key: 'thumbnail',
            version: 'gd-v1',
            maxWidth: $config->int('max_width', 4096, 1, PHP_INT_MAX),
            maxHeight: $config->int('max_height', 4096, 1, PHP_INT_MAX),
            maxPixels: $config->int('max_pixels', ImageLimits::MAX_PIXELS, 1, PHP_INT_MAX),
            maxOutputBytes: $config->int('max_output_bytes', 10_485_760, 1, PHP_INT_MAX),
        );
    }
}
