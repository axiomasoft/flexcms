<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use stdClass;

final readonly class PreparedPlacement
{
    public function __construct(
        public PlacementRef $ref,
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
        return new self(
            new PlacementRef(self::str($row->placement_id ?? $row->id ?? null), max(1, self::int($row->file_version ?? $row->version ?? 1))),
            self::str($row->owner_id ?? $row->consumer ?? null),
            self::str($row->slot_key ?? $row->use_id ?? null),
            self::str($row->profile ?? 'image'),
            self::str($row->sha256 ?? null),
            self::str($row->mime_type ?? null),
            self::int($row->size_bytes ?? 0),
            self::int($row->width ?? 0),
            self::int($row->height ?? 0),
        );
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
