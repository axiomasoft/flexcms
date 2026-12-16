<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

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

    public static function fromRow(object $row): self
    {
        return new self(new GrantRef($row->grant_id, $row->version), $row->consumer, $row->use_id,
            $row->profile, $row->sha256, $row->mime_type, $row->size_bytes, $row->width, $row->height);
    }
}
