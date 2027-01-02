<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use stdClass;

/**
 * Deterministic canonical JSON serialization matching 04-publication.md:
 * recursively sort all JSON object keys by string order, preserve array order,
 * emit UTF-8 without non-ASCII escaping, slash escaping, whitespace, or trailing newline.
 */
final class CanonicalJson
{
    public static function encode(mixed $value): string
    {
        return json_encode(
            self::normalize($value),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public static function hash(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $vars = get_object_vars($value);
            if ($vars === []) {
                return new stdClass;
            }
            ksort($vars, SORT_STRING);
            $out = [];
            foreach ($vars as $k => $v) {
                $out[(string) $k] = self::normalize($v);
            }

            return (object) $out;
        }

        if (! is_array($value)) {
            return $value;
        }

        if ($value === []) {
            return [];
        }

        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = self::normalize($item);
            }

            return $out;
        }

        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = self::normalize($v);
        }

        return $out;
    }
}
