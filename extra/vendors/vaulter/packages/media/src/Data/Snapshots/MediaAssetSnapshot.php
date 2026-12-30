<?php

declare(strict_types=1);

namespace Vaulter\Media\Data\Snapshots;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;

/**
 * Reusable CAS media asset surfaced by the tenant asset library browser (deduplicated by `blobId`).
 */
#[Api(since: '1.0')]
final readonly class MediaAssetSnapshot
{
    #[Internal]
    public function __construct(
        public string $blobId,
        public string $sha256,
        public string $name,
        public string $fileName,
        public string $mimeType,
        public int $sizeBytes,
        public ?int $width,
        public ?int $height,
        public ?string $url,
        public ?string $previewUrl,
        public int $attachmentCount,
        public DateTimeImmutable $latestAttachedAt,
    ) {}

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }
}
