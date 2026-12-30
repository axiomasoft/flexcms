<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

final readonly class WireSigner
{
    public function __construct(private KeyRingInterface $keys) {}

    public function sign(string $issuerCell, string $signingString): string
    {
        $key = $this->keys->signingKey($issuerCell);

        return 'v1;kid='.$key->id.';sig='.$key->mac($signingString);
    }
}
