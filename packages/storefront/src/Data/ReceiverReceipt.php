<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

final readonly class ReceiverReceipt
{
    public function __construct(
        public string $source,
        public string $eventId,
        public string $eventSha256,
        public string $receiptId,
        public int $httpStatus,
        public string $deliveryId,
        public string $attemptId,
        public int $timestamp,
    ) {}
}
