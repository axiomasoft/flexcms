<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Support;

use Flex\Dam\Data\ImageLimits;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;
use Packman\Config\Contracts\ConfigSection;

/** @internal */
#[Internal]
final class MediaConfigSection implements ConfigReportSection, ConfigSection
{
    public function key(): string
    {
        return 'flex-media';
    }

    public function settingsClass(): string
    {
        return MediaOptions::class;
    }

    public function compile(ConfigReader $config): MediaOptions
    {
        $purposes = $config->stringList('purposes', ['attachment']);
        $allowed = $config->stringList('allowed_mime_types', []);
        if ($purposes === []) {
            $config->fail('purposes', 'must include at least one upload purpose');
        }
        if ($allowed === []) {
            $config->fail('allowed_mime_types', 'must include at least one MIME type');
        }

        $sweepCron = $config->has('sweep_cron')
            ? $config->nullableString('sweep_cron')
            : '*/5 * * * *';
        if ($sweepCron !== null && preg_match('/\A[0-9*,\/-]+(?:\s+[0-9*,\/-]+){4}\z/', trim($sweepCron)) !== 1) {
            $config->fail('sweep_cron', 'must be a 5-field cron expression or null');
            $sweepCron = null;
        } elseif (is_string($sweepCron)) {
            $sweepCron = trim($sweepCron);
        }

        return new MediaOptions(
            maxUploadBytes: $config->int('max_upload_bytes', 10_485_760, 1, PHP_INT_MAX - 1),
            limits: new ImageLimits(
                $config->int('max_image_pixels', ImageLimits::MAX_PIXELS, 1, PHP_INT_MAX),
                $config->int('max_dimension', ImageLimits::MAX_DIMENSION, 1, PHP_INT_MAX),
                $config->int('max_channels', ImageLimits::MAX_CHANNELS, 1, PHP_INT_MAX),
            ),
            purposes: $purposes,
            allowedMimeTypes: $allowed,
            conversionDriverTag: $config->string('conversion_driver_tag', 'flex.media.conversion-drivers'),
            sweepCron: $sweepCron,
        );
    }

    public function order(): int
    {
        return 30;
    }

    public function options(): array
    {
        return [];
    }

    public function secretKeys(): array
    {
        return ['flex-media.processing.imgproxy.key_hex', 'flex-media.processing.imgproxy.salt_hex'];
    }

    public function secretDefaults(): array
    {
        return [];
    }

    public function drivers(): array
    {
        return [];
    }

    public function adapters(): array
    {
        return [];
    }
}
