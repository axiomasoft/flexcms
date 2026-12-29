<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Packman\Attributes\Internal;

/** Codec of the in-tests `test.counter` node. */
#[Internal]
final class CounterCodec implements NodeCodec
{
    public function decode(array $data): MessageNodePayload
    {
        return CounterData::fromArray($data);
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }
}
