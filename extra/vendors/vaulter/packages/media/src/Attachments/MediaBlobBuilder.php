<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\Data\Snapshots\MediaAttachmentSnapshot;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Fluent builder for zero-copy attaching an already-uploaded CAS blob to a host model slot.
 */
#[Api(since: '1.0')]
final class MediaBlobBuilder
{
    private string $collection = 'default';

    private ?string $name = null;

    private ?string $fileName = null;

    private ?FocalPoint $focalPoint = null;

    /** @var array<string, mixed> */
    private array $properties = [];

    #[Internal]
    public function __construct(
        private readonly MediaLibrary $library,
        private readonly Model $owner,
        private readonly int|string $blobId,
    ) {}

    public function toCollection(string $collection): self
    {
        $this->collection = $collection;

        return $this;
    }

    public function withName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function withFileName(?string $fileName): self
    {
        $this->fileName = $fileName;

        return $this;
    }

    public function withFocalPoint(?FocalPoint $focalPoint): self
    {
        $this->focalPoint = $focalPoint;

        return $this;
    }

    /** @param array<string, mixed> $properties */
    public function withProperties(array $properties): self
    {
        $this->properties = [...$this->properties, ...$properties];

        return $this;
    }

    public function save(): MediaAttachmentSnapshot
    {
        return $this->library->attachBlob(
            owner: $this->owner,
            blobId: $this->blobId,
            collection: $this->collection,
            name: $this->name,
            fileName: $this->fileName,
            focalPoint: $this->focalPoint,
            customProperties: $this->properties,
        );
    }
}
