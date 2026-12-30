<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Data;

final readonly class TransformSpec
{
    public function __construct(
        public int $width,
        public ?int $height = null,
        public string $fit = 'cover',
        public string $format = 'webp',
        public int $quality = 82,
        public float $focalX = 0.5,
        public float $focalY = 0.5,
        public bool $asyncAllowed = false,
    ) {}

    public function focalHash(): string
    {
        return substr(hash('sha256', sprintf('%.4f:%.4f', $this->focalX, $this->focalY)), 0, 16);
    }

    public function specHash(): string
    {
        return substr(
            hash(
                'sha256',
                sprintf(
                    'w=%d|h=%s|fit=%s|fmt=%s|q=%d|fx=%.4f|fy=%.4f',
                    $this->width,
                    $this->height !== null ? (string) $this->height : 'auto',
                    $this->fit,
                    $this->format,
                    $this->quality,
                    $this->focalX,
                    $this->focalY,
                ),
            ),
            0,
            16,
        );
    }
}
