<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

use DateTimeImmutable;

final readonly class DeliveryAttempt
{
    public function __construct(
        public string $source,
        public string $eventId,
        public string $orderId,
        public string $deliveryId,
        public string $attemptId,
        public int $attemptNumber,
        public string $restoreEpoch,
        public string $canonicalPath,
        public string $rawBody,
        public string $eventSha256,
        public DateTimeImmutable $now,
    ) {}
}
