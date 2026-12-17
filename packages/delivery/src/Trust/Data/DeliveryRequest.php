<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

use DateTimeImmutable;

final readonly class DeliveryRequest
{
    public function __construct(
        public string $installationId,
        public ?string $releaseId,
        public ?string $packageId,
        public ?string $expectedDigest,
        public DateTimeImmutable $now,
        public ?string $expectedIssuer = null,
    ) {}
}
