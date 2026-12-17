<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

final readonly class ReceiverReceipt
{
    public function __construct(
        public string $source,
        public string $eventId,
        public string $eventSha256,
        public string $receiptId,
        public string $orderId,
        public bool $created,
    ) {}
}
