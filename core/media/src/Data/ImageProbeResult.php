<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

final readonly class ImageProbeResult
{
    public function __construct(
        public string $mimeType,
        public int $width,
        public int $height,
        public int $channels,
        public int $orientation = 1,
        public bool $hasExif = false,
        public ?string $iccProfile = null,
    ) {}

    public function pixels(): int
    {
        return $this->width * $this->height;
    }
}
