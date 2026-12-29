<?php

declare(strict_types=1);

return [
    'max_upload_bytes' => 10 * 1024 * 1024,
    'max_image_pixels' => 50_000_000,
    'max_megapixels' => 50,
    'low_memory_max_megapixels' => 25,
    'max_dimension' => 12_000,
    'max_channels' => 5,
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
    'conversion_driver_tag' => 'corex.media.conversion-drivers',
    'conversion' => [
        'thumbnail' => [
            'max_width' => 4096,
            'max_height' => 4096,
            'max_pixels' => 50_000_000,
            'max_output_bytes' => 10 * 1024 * 1024,
        ],
    ],
    'scanner' => [
        'driver' => 'clamav',
        'endpoint' => 'unix:///run/clamav/clamd.ctl',
        'timeout_seconds' => 60,
        'enabled_on_upload' => false,
    ],
    'processing' => [
        'driver' => 'gd',
        'vips_binary' => 'vips',
        'imgproxy' => [
            'base_url' => '',
            'key' => '',
            'salt' => '',
        ],
    ],
    'gc' => [
        'grace_hours' => 24,
        'batch_size' => 100,
    ],
];
