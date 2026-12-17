<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

final readonly class ReceiptLookup
{
    public function __construct(
        public bool $found,
        public ?ReceiverReceipt $receipt,
        public int $httpStatus,
        public string $deliveryId,
        public string $attemptId,
        public int $timestamp,
    ) {}
}
