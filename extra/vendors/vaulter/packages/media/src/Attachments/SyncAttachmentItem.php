<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

/**
 * One desired item when synchronizing a model's media collection via {@see MediaLibrary::syncCollection()}.
 * Exactly one of `$attachmentId`, `$blobId`, or `$input` is supplied.
 */
#[Api(since: '1.0')]
final readonly class SyncAttachmentItem
{
    /**
     * @param array<string, mixed>|null $customProperties null preserves existing properties when keeping an attachment
     */
    private function __construct(
        public ?string $attachmentId,
        public ?string $blobId,
        public ?MediaInput $input,
        public ?string $name,
        public ?string $fileName,
        public ?FocalPoint $focalPoint,
        public bool $updateFocalPoint,
        public ?array $customProperties,
    ) {}

    /**
     * Keep an existing attachment in the collection, optionally updating its metadata or focal point.
     *
     * @param array<string, mixed>|null $customProperties
     */
    public static function keep(
        string $attachmentId,
        ?string $name = null,
        ?FocalPoint $focalPoint = null,
        bool $updateFocalPoint = false,
        ?array $customProperties = null,
    ): self {
        if ($attachmentId === '') {
            throw new InvalidArgumentException('Attachment ID must be non-empty.');
        }

        return new self(
            attachmentId: $attachmentId,
            blobId: null,
            input: null,
            name: $name,
            fileName: null,
            focalPoint: $focalPoint,
            updateFocalPoint: $updateFocalPoint,
            customProperties: $customProperties,
        );
    }

    /**
     * Attach an already-uploaded CAS blob without copying its bytes.
     *
     * @param array<string, mixed> $customProperties
     */
    public static function fromBlob(
        string $blobId,
        ?string $name = null,
        ?string $fileName = null,
        ?FocalPoint $focalPoint = null,
        array $customProperties = [],
    ): self {
        if ($blobId === '') {
            throw new InvalidArgumentException('Blob ID must be non-empty.');
        }

        return new self(
            attachmentId: null,
            blobId: $blobId,
            input: null,
            name: $name,
            fileName: $fileName,
            focalPoint: $focalPoint,
            updateFocalPoint: $focalPoint !== null,
            customProperties: $customProperties,
        );
    }

    /**
     * Upload a new binary input into CAS and attach it to the collection.
     *
     * @param array<string, mixed> $customProperties
     */
    public static function fromInput(
        MediaInput $input,
        ?string $name = null,
        ?FocalPoint $focalPoint = null,
        array $customProperties = [],
    ): self {
        return new self(
            attachmentId: null,
            blobId: null,
            input: $input,
            name: $name,
            fileName: null,
            focalPoint: $focalPoint,
            updateFocalPoint: $focalPoint !== null,
            customProperties: $customProperties,
        );
    }
}
