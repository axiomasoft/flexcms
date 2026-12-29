<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Identity\SellerRef;
use Commerz\Money\Money;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Enums\OrderState;
use Packman\Attributes\Api;

#[Api(since: '0.1')]
final readonly class CheckoutGroupAllocationView
{
    public function __construct(
        public OrderId $orderId,
        public SellerRef $sellerRef,
        public Money $subtotal,
        public Money $discount,
        public Money $delivery,
        public Money $tax,
        public Money $total,
        public Money $captured,
        public Money $refunded,
        public OrderState $status,
    ) {}
}
