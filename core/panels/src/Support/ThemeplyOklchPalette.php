<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Support;

final class ThemeplyOklchPalette
{
    public const string DEFAULT_PRIMARY = 'oklch(0.55 0.19 258)';

    public const string DEFAULT_SUCCESS = 'oklch(0.62 0.17 152)';

    public const string DEFAULT_WARNING = 'oklch(0.75 0.16 75)';

    public const string DEFAULT_DANGER = 'oklch(0.58 0.22 25)';

    public const string DEFAULT_INFO = 'oklch(0.62 0.15 235)';

    public const string DEFAULT_GRAY = 'oklch(0.55 0.02 255)';

    /** @return array<string, string> */
    public static function colors(?string $primaryOverride = null): array
    {
        $primary = $primaryOverride !== null
            ? (ThemeColorSanitizer::sanitize($primaryOverride, self::DEFAULT_PRIMARY) ?? self::DEFAULT_PRIMARY)
            : self::DEFAULT_PRIMARY;

        return [
            'primary' => $primary,
            'success' => self::DEFAULT_SUCCESS,
            'warning' => self::DEFAULT_WARNING,
            'danger' => self::DEFAULT_DANGER,
            'info' => self::DEFAULT_INFO,
            'gray' => self::DEFAULT_GRAY,
        ];
    }
}
