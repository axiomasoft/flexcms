<?php

declare(strict_types=1);

namespace Tests\Support;

use Flex\Render\Data\ThemeplyOptions;

final class ThemeplyFixture
{
    public static function create(string $dir): ThemeplyOptions
    {
        $dist = $dir.'/dist';
        mkdir($dist, 0755, true);
        $css = "*,*::before,*::after{box-sizing:border-box}\n";
        file_put_contents($dist.'/reset.css', $css);
        file_put_contents($dir.'/package.json', json_encode([
            'name' => '@themeply/test',
            'exports' => ['./reset.css' => './dist/reset.css'],
        ], JSON_THROW_ON_ERROR));

        return new ThemeplyOptions(
            path: $dir,
            commit: str_repeat('a', 40),
            lock: str_repeat('b', 64),
            export: './reset.css',
            sourceSha256: hash('sha256', $css),
            variants: ['cms' => '#0f4c81', 'studio' => '#0f4c81', 'store' => '#0f4c81'],
        );
    }
}
