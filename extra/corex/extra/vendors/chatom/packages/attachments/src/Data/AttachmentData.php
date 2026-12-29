<?php

declare(strict_types=1);

namespace Chatom\Attachments\Data;

use Chatom\Attachments\Internal\Support\ImmutableJson;
use Chatom\Storage\Enums\MediaKind;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use TypeError;

/**
 * Metadata of a single attachment. The binary lives behind StorageDriver; only
 * the resolved url and descriptive metadata travel through the domain.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AttachmentData
{
    /**
     * @param  array<string, mixed>  $meta  width/height/duration/waveform, etc.
     */
    public function __construct(
        public MediaKind $type,
        public string $url,
        public int $sizeBytes,
        public ?string $name = null,
        array $meta = [],
    ) {
        $this->meta = ImmutableJson::object($meta);
    }

    /** @var array<string, mixed> */
    public array $meta;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function from(array $attributes): self
    {
        $type = $attributes['type'] ?? null;
        $url = $attributes['url'] ?? null;
        $size = $attributes['size_bytes'] ?? $attributes['sizeBytes'] ?? null;
        $name = $attributes['name'] ?? null;
        $meta = $attributes['meta'] ?? [];

        if ((! $type instanceof MediaKind && ! is_string($type))
            || ! is_string($url) || ! is_int($size)
            || ($name !== null && ! is_string($name)) || ! is_array($meta)) {
            throw new TypeError('Invalid attachment metadata types.');
        }
        $metadata = [];
        foreach ($meta as $key => $value) {
            if (! is_string($key)) {
                throw new TypeError('Attachment metadata keys must be strings.');
            }
            $metadata[$key] = $value;
        }

        return new self(
            type: $type instanceof MediaKind ? $type : MediaKind::from($type),
            url: $url,
            sizeBytes: $size,
            name: $name,
            meta: $metadata,
        );
    }
}
