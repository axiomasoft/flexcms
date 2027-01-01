<?php

declare(strict_types=1);

namespace Flex\Dam\Data;

use Flex\Dam\Exceptions\MediaSecurityException;
use InvalidArgumentException;

/** All entry points enforce the same limits before decoding any pixel buffer. */
final readonly class ImageLimits
{
    public const int MAX_PIXELS = 50_000_000;

    public const int MAX_DIMENSION = 12_000;

    public const int MAX_CHANNELS = 5;

    public function __construct(
        public int $maxPixels = self::MAX_PIXELS,
        public int $maxDimension = self::MAX_DIMENSION,
        public int $maxChannels = self::MAX_CHANNELS,
    ) {
        if (min($maxPixels, $maxDimension, $maxChannels) < 1) {
            throw new InvalidArgumentException('Raster limits must be positive.');
        }
    }

    public function check(int $width, int $height, int $channels): void
    {
        if (min($width, $height, $channels) < 1) {
            throw new MediaSecurityException('invalid_image', 422, 'Invalid image dimensions or channel count.');
        }
        // Division also works for untrusted dimensions whose product would overflow.
        if (max($width, $height) > $this->maxDimension || $width > intdiv($this->maxPixels, $height) || $channels > $this->maxChannels) {
            throw new MediaSecurityException('pixel_bomb', 422, "Image {$width}x{$height} with $channels channels exceeds the raster limits.");
        }
    }
}
