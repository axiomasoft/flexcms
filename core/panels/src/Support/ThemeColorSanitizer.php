<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Support;

final class ThemeColorSanitizer
{
    private const string HEX_PATTERN = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/';

    private const string OKLCH_PATTERN = '/^oklch\(\s*\d{1,3}(?:\.\d+)?%?\s+\d+(?:\.\d+)?\s+\d{1,3}(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*\/\s*(?:\d+(?:\.\d+)?%?))?\s*\)$/i';

    private const string RGB_PATTERN = '/^rgba?\(\s*\d{1,3}%?(?:\s*,\s*|\s+)\d{1,3}%?(?:\s*,\s*|\s+)\d{1,3}%?(?:\s*(?:,|\/)\s*(?:\d+(?:\.\d+)?%?))?\s*\)$/i';

    private const string HSL_PATTERN = '/^hsla?\(\s*\d{1,3}(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*(?:,|\/)\s*(?:\d+(?:\.\d+)?%?))?\s*\)$/i';

    public static function sanitize(string $value, ?string $fallback = null): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || strlen($trimmed) > 80) {
            return $fallback;
        }

        if (preg_match('/[;{}<>\\"\'`\r\n\0]|\/\*|url\s*\(|expression\s*\(|var\s*\(/i', $trimmed) === 1) {
            return $fallback;
        }

        if (
            preg_match(self::HEX_PATTERN, $trimmed) === 1
            || preg_match(self::OKLCH_PATTERN, $trimmed) === 1
            || preg_match(self::RGB_PATTERN, $trimmed) === 1
            || preg_match(self::HSL_PATTERN, $trimmed) === 1
        ) {
            return $trimmed;
        }

        return $fallback;
    }
}
