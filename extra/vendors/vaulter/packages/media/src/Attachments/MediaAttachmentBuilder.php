<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\Data\Snapshots\MediaAttachmentSnapshot;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

/**
 * Fluent builder for attaching a binary {@see MediaInput} to a host model slot.
 */
#[Api(since: '1.0')]
final class MediaAttachmentBuilder
{
    private string $collection = 'default';

    private ?string $name = null;

    private ?FocalPoint $focalPoint = null;

    /** @var array<string, mixed> */
    private array $properties = [];

    private ?string $disk = null;

    #[Internal]
    public function __construct(
        private readonly MediaLibrary $library,
        private readonly Model $owner,
        private readonly MediaInput $input,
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

    public function onDisk(?string $disk): self
    {
        $this->disk = $disk;

        return $this;
    }

    public function save(): MediaAttachmentSnapshot
    {
        return $this->library->attach(
            owner: $this->owner,
            input: $this->input,
            collection: $this->collection,
            name: $this->name,
            focalPoint: $this->focalPoint,
            customProperties: $this->properties,
            disk: $this->disk,
        );
    }
}
