<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

use CoreX\Media\Enums\AssetVisibility;

final readonly class AssetUpload
{
    /**
     * @param  list<string>  $tagSlugs
     */
    public function __construct(
        public string $requestKey,
        public string $originalName,
        public string $bytes,
        public ?string $declaredMimeType = null,
        public string $kind = 'attachment',
        public ?string $folderId = null,
        public AssetVisibility $visibility = AssetVisibility::Public,
        public string $altDefault = '',
        public string $title = '',
        public float $focalX = 0.5,
        public float $focalY = 0.5,
        public ?string $uploadedBy = null,
        public bool $hasSvgPermission = false,
        public array $tagSlugs = [],
    ) {}
}
