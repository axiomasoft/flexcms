<?php

declare(strict_types=1);

namespace Flex\Render\Config;

use Flex\Render\Data\ThemeplyOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class ThemeplyConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-render.themeply';
    }

    public function settingsClass(): string
    {
        return ThemeplyOptions::class;
    }

    public function compile(ConfigReader $config): ThemeplyOptions
    {
        $path = $config->string('path', '');
        if ($path === '') {
            $config->fail('path', 'A Themeply package directory is required.');
        }

        return new ThemeplyOptions(
            path: $path,
            export: $config->string('export', './reset.css'),
            sourceSha256: $this->digest($config, 'sha256', 64),
            commit: $this->digest($config, 'commit', 40),
            lock: $this->digest($config, 'lock', 64),
            variants: $config->stringMap('accents', []),
        );
    }

    private function digest(ConfigReader $config, string $key, int $length): string
    {
        $value = $config->string($key, '');
        if (strlen($value) !== $length || ! ctype_xdigit($value)) {
            $config->fail($key, "Expected $length hexadecimal digits.");
        }

        return strtolower($value);
    }
}
