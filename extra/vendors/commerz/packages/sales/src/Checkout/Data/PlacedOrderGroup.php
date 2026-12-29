<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Orders\Data\OrderView;
use Packman\Attributes\Api;

#[Api(since: '0.1')]
final readonly class PlacedOrderGroup
{
    /**
     * @param  non-empty-list<OrderView>  $orders  In canonical seller order.
     * @param  non-empty-list<CheckoutGroupAllocationView>  $allocations  In the same order as the children.
     */
    public function __construct(
        public string $groupId,
        public CartId $cartId,
        public Currency $currency,
        public Money $total,
        public array $orders,
        public array $allocations,
    ) {}
}
