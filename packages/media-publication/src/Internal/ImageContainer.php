<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

/** Require one complete container. GD alone tolerates trailing data and truncated JPEGs. */
final class ImageContainer
{
    public static function jpeg(string $bytes, bool $output): bool
    {
        $length = strlen($bytes);
        $scan = false;
        $seen = false;
        for ($i = 2; $i < $length;) {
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
            if ($scan && ($marker === 0 || ($marker >= 0xd0 && $marker <= 0xd7))) {
                continue;
            }
            if ($marker === 0xd9) {
                return $seen && $i === $length;
            }
            if ($marker === 0xd8 || $marker === 0 || $i + 2 > $length
                || ($output && $marker >= 0xe1 && $marker <= 0xef)) {
                return false;
            }
            $size = unpack('n', $bytes, $i)[1];
            if ($size < 2 || $size > $length - $i) {
                return false;
            }
            $scan = $marker === 0xda;
            $seen = $seen || $scan;
            $i += $size;
        }
        return false;
    }

    public static function png(string $bytes, bool $output): bool
    {
        $length = strlen($bytes);
        for ($i = 8; $i + 12 <= $length;) {
            $size = unpack('N', $bytes, $i)[1];
            $type = substr($bytes, $i + 4, 4);
            if ($size > $length - $i - 12 || ($output && in_array($type, ['eXIf', 'iTXt', 'zTXt', 'tEXt'], true))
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
