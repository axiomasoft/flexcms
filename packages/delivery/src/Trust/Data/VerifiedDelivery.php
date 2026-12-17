<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

use DateTimeImmutable;

final readonly class VerifiedDelivery
{
    public function __construct(
        public string $format,
        public string $issuer,
        public string $kid,
        public string $grantId,
        public string $installationId,
        public ?string $releaseId,
        public ?string $packageId,
        public string $digest,
        public DateTimeImmutable $validUntil,
        public string $deliveryRef,
        public string $envelopeDigest,
    ) {}
}
