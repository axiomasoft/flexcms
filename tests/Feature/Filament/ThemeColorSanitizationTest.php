<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use FlexCMS\Panels\PanelsServiceProvider;
use FlexCMS\Panels\Support\ThemeColorSanitizer;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

final class ThemeColorSanitizationTest extends TestCase
{
    public function test_sanitize_css_color_allows_safe_colors_and_rejects_injection(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        $app->singleton('config', static fn (): Repository => new Repository([]));
        $provider = new PanelsServiceProvider($app);
        $provider->register();
        $provider->boot();

        self::assertTrue(Str::hasMacro('sanitizeCssColor'));

        foreach ([
            '#fff',
            '#1d4ed8',
            '#1d4ed8ff',
            'oklch(0.55 0.19 258)',
            'oklch(55% 0.19 258deg / 0.8)',
            'rgb(29, 78, 216)',
            'rgba(29, 78, 216, 0.5)',
            'hsl(220, 80%, 50%)',
        ] as $valid) {
            self::assertSame($valid, ThemeColorSanitizer::sanitize($valid));
            self::assertSame($valid, Str::sanitizeCssColor($valid));
        }

        foreach ([
            'red;}body{display:none',
            'url(javascript:alert(1))',
            'expression(alert(1))',
            'var(--evil)',
            '<script>alert(1)</script>',
            '#fff;color:red',
            '',
        ] as $malicious) {
            self::assertNull(ThemeColorSanitizer::sanitize($malicious));
            self::assertSame('#000000', ThemeColorSanitizer::sanitize($malicious, '#000000'));
            self::assertNull(Str::sanitizeCssColor($malicious));
        }
    }
}
