<?php

declare(strict_types=1);

/*
 * Inputs of `php artisan flex:blocks:compile`. `themes` are directories below `themes_path`; `themeply` is the
 * directory of the installed `@themeply/css` package, pinned by the SHA-256 of its exported base stylesheet.
 */
return [
    'profile' => env('FLEXCMS_RENDER_PROFILE', 'cms'),
    'themes_path' => env('FLEXCMS_THEMES_PATH', base_path('themes')),
    'themes' => explode(',', (string) env('FLEXCMS_THEMES', 'agency,showcase')),
    'themeply' => [
        'path' => env('FLEXCMS_THEMEPLY_PATH', ''),
        'export' => './reset.css',
        'sha256' => env('FLEXCMS_THEMEPLY_SHA256', ''),
        'commit' => env('FLEXCMS_THEMEPLY_COMMIT', ''),
        'lock' => env('FLEXCMS_THEMEPLY_LOCK', ''),
        'accents' => ['cms' => '#195354', 'studio' => '#3642aa', 'store' => '#653925'],
    ],
];
