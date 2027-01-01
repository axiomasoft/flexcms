<?php

declare(strict_types=1);

return [
    'locale' => [
        'supported_tags' => ['en', 'en-US', 'ru', 'ru-RU'],
        'app_tag' => 'en',
        'explicit_fallback_tags' => ['en'],
        'allow_parent' => true,
        'max_supported_tags' => 100,
        'max_tag_length' => 128,
    ],
    'money' => [
        'metadata_version' => 'brick/1',
        'batch_limit' => 1000,
    ],
    'reference' => [
        'dataset_key' => 'geography',
        'cursor_secret' => env('FLEX_INTL_CURSOR_SECRET'),
    ],
    'formatting' => [
        'icu_enabled' => extension_loaded('intl'),
    ],
];
