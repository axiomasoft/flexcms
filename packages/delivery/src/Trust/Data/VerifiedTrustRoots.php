<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

use DateTimeImmutable;

final readonly class VerifiedTrustRoots
{
    public function __construct(
        public int $version,
        public int $previous,
        public string $kid,
        public string $publicKeyB64,
        public string $trustSetDigest,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $validUntil,
        public TrustRoots $roots,
    ) {}
}
