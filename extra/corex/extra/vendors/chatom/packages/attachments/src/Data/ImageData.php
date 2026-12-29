<?php

declare(strict_types=1);

namespace Chatom\Attachments\Data;

use Chatom\Documents\Contracts\MessageNodePayload;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Payload for the `chatom.image` built-in: a render-only node that points at an
 * attachment ALREADY carried by the message's attachments[] (storage:attachment,
 * zero new storage). The payload holds only the `attachmentIndex` into
 * that list; the binary and metadata live behind the existing AttachmentResource.
 *
 * Optional `alt` text rides along for accessibility. Hand-rolled `final readonly`
 * DTO like AttachmentData — core stays illuminate/* only.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ImageData implements MessageNodePayload
{
    public function __construct(
        public int $attachmentIndex,
        public ?string $alt = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            attachmentIndex: is_int($data['attachmentIndex'] ?? null) ? $data['attachmentIndex'] : 0,
            alt: is_string($data['alt'] ?? null) ? $data['alt'] : null,
        );
    }

    /**
     * @return array{attachmentIndex: int, alt: string|null}
     */
    public function toArray(): array
    {
        return [
            'attachmentIndex' => $this->attachmentIndex,
            'alt' => $this->alt,
        ];
    }

    /**
     * The node must reference a non-negative attachment index on its message; alt
     * text is optional. Untrusted `url` keys are prohibited so `chatom.image` can
     * never smuggle external image URLs. The index is bound-checked against the
     * actual attachments[] at attach time — here it is only shape-validated.
     *
     * @return array{attachmentIndex: list<string>, alt: list<string>, url: list<string>}
     */
    public function rules(): array
    {
        return [
            'attachmentIndex' => ['required', 'integer:strict', 'min:0'],
            'alt' => ['nullable', 'string', 'max:1024'],
            'url' => ['prohibited', 'missing'],
        ];
    }
}
