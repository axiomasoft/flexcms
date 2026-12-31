<?php

declare(strict_types=1);

namespace Flex\Dam\Data;

/**
 * Portable DTO representing a single asset item in an AssetPicker page.
 */
final readonly class AssetPickerItem
{
    public function __construct(
        public string $fileId,
        public int $version,
        public string $shortId,
        public string $slug,
        public ?string $thumbnail,
        public string $visibility,
        public float $focalX = 0.5,
        public float $focalY = 0.5,
    ) {}

    /** @return array{fileId: string, version: int, thumbnail: ?string} */
    public function toLegacyArray(): array
    {
        return [
            'fileId' => $this->fileId,
            'version' => $this->version,
            'thumbnail' => $this->thumbnail,
        ];
    }
}
