<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Data;

use Chatom\Documents\Contracts\MessageNodePayload;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Payload for the `chatom.voice-message` extension: a render-only voice_message node that
 * points at an audio attachment ALREADY carried by the message's attachments[]
 * (storage:attachment, zero new storage). The audio analogue of the built-in
 * chatom.image — the payload holds only the `attachmentIndex` into that list; the
 * binary and its metadata (crucially the server-probed `duration_ms`) live behind
 * the existing AttachmentResource.
 *
 * Duration is deliberately NOT part of the node: the renderer reads it from the
 * referenced attachment's `meta.duration_ms`, which the upload path filled from a
 * server-authoritative probe (never the client). Hand-rolled `final readonly` DTO
 * like ImageData / AttachmentData — the package stays illuminate/* only.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
readonly class VoiceMessageData implements MessageNodePayload
{
    public function __construct(
        public int $attachmentIndex,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            attachmentIndex: is_int($data['attachmentIndex'] ?? null) ? $data['attachmentIndex'] : 0,
        );
    }

    /**
     * @return array{attachmentIndex: int}
     */
    public function toArray(): array
    {
        return [
            'attachmentIndex' => $this->attachmentIndex,
        ];
    }

    /**
     * The node must reference a non-negative attachment index on its message. The
     * index is bound-checked against the actual attachments[] at attach time (the
     * same check chatom.image relies on) — here it is only shape-validated.
     *
     * @return array{attachmentIndex: list<string>}
     */
    public function rules(): array
    {
        return [
            'attachmentIndex' => ['required', 'integer:strict', 'min:0'],
        ];
    }
}
