<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Documents\Exceptions\NodePayloadException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Turns the `data` of a node into its typed payload and back. A codec is instantiated with `new` (no container, no
 * constructor arguments) and must be a pure function of its input.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface NodeCodec
{
    /**
     * @param  array<string, mixed>  $data  data AT the current definition version
     *
     * @throws NodePayloadException the data cannot be decoded
     */
    public function decode(array $data): MessageNodePayload;

    /** @return array<string, mixed> */
    public function encode(MessageNodePayload $payload): array;
}
