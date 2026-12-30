<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Data;

use DateTimeImmutable;
use FlexCMS\Dam\Enums\AssetStatus;
use FlexCMS\Dam\Enums\AssetVisibility;

final readonly class AssetRecord
{
    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        public string $id,
        public string $installationId,
        public string $scopeType,
        public string $scopeId,
        public ?string $folderId,
        public string $shortId,
        public string $slug,
        public ?string $blobId,
        public string $sha256,
        public string $mimeType,
        public string $kind,
        public int $sizeBytes,
        public ?int $width,
        public ?int $height,
        public float $focalX,
        public float $focalY,
        public AssetVisibility $visibility,
        public AssetStatus $status,
        public string $altDefault,
        public string $title,
        public int $version,
        public ?string $uploadedBy,
        public ?DateTimeImmutable $deletedAt,
        public ?DateTimeImmutable $revokedAt,
        public array $tags = [],
    ) {}

    public function extension(): string
    {
        return match ($this->mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/avif' => 'avif',
            'image/svg+xml' => 'svg',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            default => 'bin',
        };
    }

    public function isRevoked(): bool
    {
        return $this->status === AssetStatus::Revoked || $this->revokedAt instanceof DateTimeImmutable;
    }
}
