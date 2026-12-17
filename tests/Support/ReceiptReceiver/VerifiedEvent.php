<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

final readonly class VerifiedEvent
{
    public function __construct(
        public string $source,
        public string $eventId,
        public string $type,
        public int $version,
        public bool $testMode,
        public string $scopeRef,
        public string $orderId,
        public string $rawBody,
        public string $eventSha256,
        public string $deliveryId,
        public string $attemptId,
    ) {}
}
