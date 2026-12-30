<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Events;

/**
 * Pure serialization and canonical payload hashing contract for EventEnvelope instances.
 */
interface EventCodec
{
    public function encode(EventEnvelope $envelope): string;

    public function decode(string $encoded): EventEnvelope;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function hashPayload(array $payload): string;
}
