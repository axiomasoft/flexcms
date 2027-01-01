<?php

declare(strict_types=1);

namespace Flex\Media\Config;

use Flex\Media\Data\MediaOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class MediaConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'flexcms.media';
    }

    public function settingsClass(): string
    {
        return MediaOptions::class;
    }

    public function compile(ConfigReader $config): MediaOptions
    {
        $key = $config->nullableString('signing_key');
        if ($key !== null && strlen($key) < 16) {
            $config->fail('signing_key', 'Signing keys must contain at least 16 bytes.');
        }

        return new MediaOptions($key);
    }
}
