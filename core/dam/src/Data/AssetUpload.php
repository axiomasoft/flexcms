<?php

declare(strict_types=1);

namespace Flex\Dam\Data;

use Flex\Dam\Enums\AssetVisibility;

final readonly class AssetUpload
{
    /** Sources uploaded by page editors must only be served through checked derivatives. */
    public const string PAGE_IMAGE = 'page-image';

    public const array PAGE_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** The editor request key has always been normalized by DAM before storage. */
    public static function pageImageKey(string $sha256): string
    {
        return hash('sha256', 'panel-'.$sha256);
    }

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
