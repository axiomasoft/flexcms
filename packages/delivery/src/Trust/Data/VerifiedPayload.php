<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class VerifiedPayload
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, 'object'|'array'>  $jsonTypes
     */
    public function __construct(
        public string $format,
        public string $kid,
        public string $issuer,
        public string $role,
        public string $rawEnvelopeBytes,
        public string $envelopeDigest,
        public string $rawPayloadBytes,
        public array $data,
        public array $jsonTypes = [],
    ) {}
}
