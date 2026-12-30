<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Data;

final readonly class TransformedAsset
{
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public string $sha256,
        public int $sizeBytes,
        public int $width,
        public int $height,
        public bool $exifStripped,
        public bool $iccPreserved,
        public string $specHash,
        public string $focalHash,
    ) {}
}
