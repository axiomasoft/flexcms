<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

/** Require one complete container. GD alone tolerates trailing data and truncated JPEGs. */
final class ImageContainer
{
    // GD writes this fixed COM immediately after JFIF even for a newly created thumbnail.
    private const GD_HEADER = "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x01\x00\x60\x00\x60\x00\x00"
        ."\xff\xfe\x00\x3bCREATOR: gd-jpeg v1.0 (using IJG JPEG v62), quality = 85\n";

    public static function jpeg(string $bytes, bool $output): bool
    {
        $length = strlen($bytes);
        $scan = false;
        $seen = false;
        $i = $output && str_starts_with($bytes, self::GD_HEADER) ? strlen(self::GD_HEADER) : 2;
        while ($i < $length) {
            if ($scan) {
                $i = strpos($bytes, "\xff", $i);
                if ($i === false) {
                    return false;
                }
            }
            if ($bytes[$i] !== "\xff") {
                return false;
            }
            $i += strspn($bytes, "\xff", $i);
            if ($i >= $length) {
                return false;
            }
            $marker = ord($bytes[$i++]);
            if ($scan && ($marker === 0 || ($marker >= 0xD0 && $marker <= 0xD7))) {
                continue;
            }
            if ($marker === 0xD9) {
                return $seen && $i === $length;
            }
            if ($marker === 0xD8 || $marker === 0 || $i + 2 > $length
                || ($output && (($marker >= 0xE1 && $marker <= 0xEF) || $marker === 0xFE))) {
                return false;
            }
            $unpacked = unpack('n', $bytes, $i);
            if (! is_array($unpacked) || ! isset($unpacked[1]) || ! is_int($unpacked[1])) {
                return false;
            }
            $size = $unpacked[1];
            if ($size < 2 || $size > $length - $i) {
                return false;
            }
            $scan = $marker === 0xDA;
            $seen = $seen || $scan;
            $i += $size;
        }

        return false;
    }

    public static function png(string $bytes, bool $output): bool
    {
        $length = strlen($bytes);
        for ($i = 8; $i + 12 <= $length;) {
            $unpacked = unpack('N', $bytes, $i);
            if (! is_array($unpacked) || ! isset($unpacked[1]) || ! is_int($unpacked[1])) {
                return false;
            }
            $size = $unpacked[1];
            $type = substr($bytes, $i + 4, 4);
            if ($size < 0 || $size > $length - $i - 12 || ($output && in_array($type, ['eXIf', 'iTXt', 'zTXt', 'tEXt'], true))
                || hash('crc32b', substr($bytes, $i + 4, $size + 4), true) !== substr($bytes, $i + 8 + $size, 4)) {
                return false;
            }
            $i += $size + 12;
            if ($type === 'IEND') {
                return $size === 0 && $i === $length;
            }
        }

        return false;
    }
}
