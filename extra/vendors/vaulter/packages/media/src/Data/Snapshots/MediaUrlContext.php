<?php

declare(strict_types=1);

namespace Vaulter\Media\Data\Snapshots;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Immutable context passed to {@see MediaUrlResolver}
 * for generating public, temporary/signed, or CDN-transformed URLs without exposing internal models.
 */
#[Api(since: '1.0')]
final readonly class MediaUrlContext
{
    #[Internal]
    public function __construct(
        public BlobSnapshot $blob,
        public ?string $attachmentId,
        public string $fileName,
        public string $mimeType,
        public bool $encrypted,
        public ?string $storageVersion = null,
        public ?string $conversion = null,
        public ?FocalPoint $focalPoint = null,
    ) {}
}
