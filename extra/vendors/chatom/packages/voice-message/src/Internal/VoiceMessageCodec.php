<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\VoiceMessage\Data\VoiceMessageData;
use Packman\Attributes\Internal;
use Throwable;

/** Codec of the `chatom.voice-message` node. */
#[Internal]
final class VoiceMessageCodec implements NodeCodec
{
    public function decode(array $data): MessageNodePayload
    {
        try {
            return VoiceMessageData::fromArray($data);
        } catch (Throwable $exception) {
            throw new NodePayloadException('hydration_failed', message: $exception->getMessage());
        }
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }
}
