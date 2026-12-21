<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class RootProposal
{
    /**
     * @param  list<array{kid: string, signatureB64: string}>  $signatures
     */
    public function __construct(
        public string $payloadB64,
        public array $signatures,
        public string $trustSetRawBytes,
    ) {}
}
