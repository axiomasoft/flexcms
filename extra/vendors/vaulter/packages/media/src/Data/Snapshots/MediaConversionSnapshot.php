<?php

declare(strict_types=1);

namespace Vaulter\Media\Data\Snapshots;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;

/**
 * Immutable read-only view of a materialized media conversion backed by a CAS blob.
 */
#[Api(since: '1.0')]
final readonly class MediaConversionSnapshot
{
    #[Internal]
    public function __construct(
        public string $id,
        public string $attachmentId,
        public string $blobId,
        public string $conversion,
        public string $specHash,
        public string $mimeType,
        public int $sizeBytes,
        public ?int $width,
        public ?int $height,
        public ?string $url,
        public DateTimeImmutable $createdAt,
    ) {}
}
