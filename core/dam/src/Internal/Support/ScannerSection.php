<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Support;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;
use Vaulter\Media\Content\ClamAvContentScanner;
use Vaulter\Media\Contracts\Cas\ContentScanner;

/** @internal */
#[Internal]
final class ScannerSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-media.scanner';
    }

    public function settingsClass(): string
    {
        return ScannerOptions::class;
    }

    public function compile(ConfigReader $config): ScannerOptions
    {
        return new ScannerOptions(
            driver: $config->className('driver', ClamAvContentScanner::class, ContentScanner::class),
            endpoint: $config->string('endpoint', 'unix:///run/clamav/clamd.ctl'),
            timeoutSeconds: $config->int('timeout_seconds', 60, 1, PHP_INT_MAX),
            enabledOnUpload: $config->bool('enabled_on_upload', false),
        );
    }
}
