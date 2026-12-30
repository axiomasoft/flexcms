<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

use CoreX\Media\Contracts\AssetConversionResolver;

/**
 * Ready pre-rendered media conversion metadata returned by {@see AssetConversionResolver}.
 */
final readonly class AssetConversionRecord
{
    public function __construct(
        public string $blobId,
        public string $mimeType,
        public int $sizeBytes,
        public ?int $width = null,
        public ?int $height = null,
    ) {}
}
