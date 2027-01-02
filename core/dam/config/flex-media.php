<?php

declare(strict_types=1);

use Flex\Dam\Data\ImageLimits;
use Flex\Dam\Enums\ImageDriver;
use Vaulter\Media\Content\ClamAvContentScanner;

return [
    'max_upload_bytes' => 10 * 1024 * 1024,
    // Set to null when an external cron invokes flex:media:sweep directly.
    'sweep_cron' => '*/5 * * * *',
    'max_image_pixels' => ImageLimits::MAX_PIXELS,
    'max_dimension' => ImageLimits::MAX_DIMENSION,
    'max_channels' => ImageLimits::MAX_CHANNELS,
    'purposes' => ['attachment'],
    'allowed_mime_types' => [
        'application/octet-stream',
        'application/pdf',
        'image/avif',
        'image/gif',
        'image/jpeg',
        'image/png',
        'image/svg+xml',
        'image/webp',
        'text/plain',
    ],
    'conversion_driver_tag' => 'flex.media.conversion-drivers',
    'conversion' => [
        'thumbnail' => [
            'max_width' => 4096,
            'max_height' => 4096,
            'max_pixels' => ImageLimits::MAX_PIXELS,
            'max_output_bytes' => 10 * 1024 * 1024,
        ],
    ],
    'scanner' => [
        'driver' => ClamAvContentScanner::class,
        'endpoint' => 'unix:///run/clamav/clamd.ctl',
        'timeout_seconds' => 60,
        'enabled_on_upload' => false,
    ],
    'processing' => [
        'driver' => ImageDriver::Gd->value,
        'vips_binary' => 'vips',
        // Provide base_url, key_hex and salt_hex together when selecting imgproxy.
        'imgproxy' => [],
    ],
];
