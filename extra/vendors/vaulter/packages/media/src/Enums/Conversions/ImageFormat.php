<?php

declare(strict_types=1);

namespace Vaulter\Media\Enums\Conversions;

use Packman\Attributes\Api;

/**
 * Target output encoding format for image conversions.
 */
#[Api(since: '1.0')]
enum ImageFormat: string
{
    case Original = 'original';
    case Jpeg = 'jpeg';
    case Png = 'png';
    case Webp = 'webp';
    case Avif = 'avif';

    public function mimeType(?string $sourceMime = null): string
    {
        return match ($this) {
            self::Jpeg => 'image/jpeg',
            self::Png => 'image/png',
            self::Webp => 'image/webp',
            self::Avif => 'image/avif',
            self::Original => $sourceMime ?? 'application/octet-stream',
        };
    }

    public function extension(?string $sourceMime = null): string
    {
        return match ($this) {
            self::Jpeg => 'jpg',
            self::Png => 'png',
            self::Webp => 'webp',
            self::Avif => 'avif',
            self::Original => match ($sourceMime) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/avif' => 'avif',
                'image/gif' => 'gif',
                default => 'bin',
            },
        };
    }
}
