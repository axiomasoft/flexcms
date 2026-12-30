<?php

declare(strict_types=1);

namespace Vaulter\Media\Data\Snapshots;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Immutable read-only view of a model's media attachment backed by a CAS blob.
 * Contains pre-resolved URLs and materialized conversions without leaking Eloquent models.
 */
#[Api(since: '1.0')]
final readonly class MediaAttachmentSnapshot
{
    /**
     * @param array<string, mixed>                   $customProperties
     * @param array<string, MediaConversionSnapshot> $conversions
     */
    #[Internal]
    public function __construct(
        public string $id,
        public ?string $tenantId,
        public string $modelType,
        public string $modelId,
        public string $collection,
        public string $blobId,
        public string $name,
        public string $fileName,
        public string $mimeType,
        public int $sizeBytes,
        public ?int $width,
        public ?int $height,
        public ?FocalPoint $focalPoint,
        public int $sortOrder,
        public array $customProperties,
        public ?string $url,
        public array $conversions,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    public function url(?string $conversion = null): ?string
    {
        if ($conversion === null || $conversion === '') {
            return $this->url;
        }

        return $this->conversions[$conversion]->url ?? null;
    }

    public function hasConversion(string $conversion): bool
    {
        return isset($this->conversions[$conversion]);
    }

    public function conversion(string $conversion): ?MediaConversionSnapshot
    {
        return $this->conversions[$conversion] ?? null;
    }

    public function property(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->customProperties) ? $this->customProperties[$key] : $default;
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }

    /** CSS `object-position` string (`50.00% 50.00%` when no custom focal point is set). */
    public function focalPointCss(): string
    {
        return ($this->focalPoint ?? FocalPoint::center())->cssPosition();
    }
}
