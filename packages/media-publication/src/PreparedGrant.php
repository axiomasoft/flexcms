<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\Sites\Denied;
use stdClass;

final readonly class PreparedGrant
{
    public function __construct(
        public GrantRef $ref,
        public string $consumer,
        public string $useId,
        public string $profile,
        public string $sha256,
        public string $mimeType,
        public int $sizeBytes,
        public int $width,
        public int $height,
    ) {}

    public function equals(self $other): bool
    {
        return $this->ref->equals($other->ref)
            && $this->consumer === $other->consumer
            && $this->useId === $other->useId
            && $this->profile === $other->profile
            && $this->sha256 === $other->sha256
            && $this->mimeType === $other->mimeType
            && $this->sizeBytes === $other->sizeBytes
            && $this->width === $other->width
            && $this->height === $other->height;
    }

    public static function fromRow(stdClass $row): self
    {
        if (! is_string($row->grant_id)
            || ! is_int($row->version)
            || ! is_string($row->consumer)
            || ! is_string($row->use_id)
            || ! is_string($row->profile)
            || ! is_string($row->sha256)
            || ! is_string($row->mime_type)
            || ! is_int($row->size_bytes)
            || ! is_int($row->width)
            || ! is_int($row->height)) {
            throw new Denied('integrity', 503);
        }

        return new self(
            new GrantRef($row->grant_id, $row->version),
            $row->consumer,
            $row->use_id,
            $row->profile,
            $row->sha256,
            $row->mime_type,
            $row->size_bytes,
            $row->width,
            $row->height,
        );
    }
}
