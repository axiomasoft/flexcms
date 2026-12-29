<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Data\LinkCardData;
use Chatom\Documents\Exceptions\NodePayloadException;
use Packman\Attributes\Internal;

/** Codec of the built-in `chatom.link-card` node. */
#[Internal]
final class LinkCardCodec implements NodeCodec
{
    public function decode(array $data): MessageNodePayload
    {
        if (isset($data['url']) && ! is_string($data['url'])) {
            throw new NodePayloadException('hydration_failed', 'url', 'A link card url must be a string.');
        }

        return LinkCardData::fromArray($data);
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }
}
