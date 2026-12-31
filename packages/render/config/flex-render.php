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
        'path' => env('FLEXCMS_THEMEPLY_PATH', base_path('extra/vendors/themeply/packages/css')),
        'export' => './reset.css',
        'sha256' => env('FLEXCMS_THEMEPLY_SHA256', 'df5408f98f9458ff32f3aa7744876b642c17b33909ac2272d6ed7d38401af3de'),
        'commit' => env('FLEXCMS_THEMEPLY_COMMIT', 'cd643b9987e0d7e1d6b18907e7c7459954d9b4b6'),
        'lock' => env('FLEXCMS_THEMEPLY_LOCK', 'bfd0f6a0db77cbfaeb644577e2ef2f71b5349f93c3d43e5b12cbbb82c0cda73a'),
        'accents' => ['cms' => '#195354', 'studio' => '#3642aa', 'agency' => '#3642aa', 'store' => '#653925'],
    ],
];
