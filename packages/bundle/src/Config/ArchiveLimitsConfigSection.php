<?php

declare(strict_types=1);

namespace Flex\Bundle\Config;

use Flex\Bundle\Data\ArchiveLimits;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class ArchiveLimitsConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'flexcms.bundle';
    }

    public function settingsClass(): string
    {
        return ArchiveLimits::class;
    }

    public function compile(ConfigReader $config): ArchiveLimits
    {
        $default = new ArchiveLimits;

        return new ArchiveLimits(
            maxUnpackedBytes: $config->int('max_unpacked_bytes', $default->maxUnpackedBytes, 1, PHP_INT_MAX),
            maxBlobBytes: $config->int('max_blob_bytes', $default->maxBlobBytes, 1, PHP_INT_MAX),
            maxSectionBytes: $config->int('max_section_bytes', $default->maxSectionBytes, 1, PHP_INT_MAX),
        );
    }
}
