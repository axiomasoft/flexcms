<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Support;

/**
 * Local canonical JSON encoder/digester for Sites receipts, keeping
 * `packages/sites` free of upward dependencies on `packages/delivery`.
 */
final class CanonicalJson
{
    public static function encode(mixed $value): string
    {
        return json_encode(
            self::normalize($value),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = self::normalize($v);
        }

        return $value;
    }
}
