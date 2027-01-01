<?php

declare(strict_types=1);

namespace Flex\Media\Publication;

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
        public string $fileId,
    ) {}

    public function equals(self $other): bool
    {
        return $this->ref->equals($other->ref)
            && $this->fileId === $other->fileId
            && $this->consumer === $other->consumer
            && $this->useId === $other->useId
            && $this->profile === $other->profile
            && $this->sha256 === $other->sha256
            && $this->mimeType === $other->mimeType
            && $this->sizeBytes === $other->sizeBytes
            && $this->width === $other->width
            && $this->height === $other->height;
    }

    /** @param array<string, mixed> $entry */
    public static function fromManifest(array $entry): self
    {
        return new self(
            new PlacementRef($entry['grantId'], $entry['version']),
            $entry['consumer'],
            $entry['useId'],
            $entry['profile'],
            $entry['sha256'],
            $entry['mimeType'],
            $entry['sizeBytes'],
            $entry['width'],
            $entry['height'],
            $entry['fileRef'],
        );
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return [
            'grantId' => $this->ref->id,
            'version' => $this->ref->version,
            'consumer' => $this->consumer,
            'useId' => $this->useId,
            'profile' => $this->profile,
            'sha256' => $this->sha256,
            'mimeType' => $this->mimeType,
            'sizeBytes' => $this->sizeBytes,
            'width' => $this->width,
            'height' => $this->height,
            'fileRef' => $this->fileId,
        ];
    }
}
