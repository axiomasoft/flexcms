<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class ImageUse
{
    public function __construct(
        public string $fileRef,
        public string $alt,
        public bool $decorative,
    ) {
        if ($fileRef === '' || preg_match('#[/\\\\]|\.\.#', $fileRef) === 1 || str_contains($fileRef, "\0")) {
            throw new ContentException('invalid_image_ref', 422, 'Image fileRef must be an opaque identifier, not a filesystem path.');
        }
        if ($decorative && $alt !== '') {
            throw new ContentException('invalid_image_alt', 422, 'Decorative image must have an empty alt.');
        }
        if (! $decorative && trim($alt) === '') {
            throw new ContentException('invalid_image_alt', 422, 'Non-decorative image requires a non-empty alt.');
        }
        if (mb_strlen($alt) > 512) {
            throw new ContentException('invalid_image_alt', 422, 'Image alt exceeds 512 characters.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $allowed = ['fileRef', 'alt', 'decorative'];
        foreach (array_keys($data) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new ContentException('unknown_field', 422, "Unknown image property '{$k}'.");
            }
        }
        if (! is_string($data['fileRef'] ?? null) || ! is_string($data['alt'] ?? null) || ! is_bool($data['decorative'] ?? null)) {
            throw new ContentException('invalid_image_use', 422, 'ImageUse requires string fileRef, string alt, and bool decorative.');
        }

        return new self($data['fileRef'], $data['alt'], $data['decorative']);
    }

    /** @return array{fileRef: string, alt: string, decorative: bool} */
    public function toArray(): array
    {
        return [
            'fileRef' => $this->fileRef,
            'alt' => $this->alt,
            'decorative' => $this->decorative,
        ];
    }
}
