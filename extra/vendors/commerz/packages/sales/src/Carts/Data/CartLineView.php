<?php

declare(strict_types=1);

namespace Commerz\Sales\Carts\Data;

use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Packman\Attributes\Api;

#[Api(since: '0.1')]
final readonly class CartLineView
{
    public function __construct(
        public string $id,
        public SellableRef $sellable,
        public int $quantity,
        public ?SellerRef $sellerRef = null,
        public string $qtyUnit = 'each',
        public int $qtyScale = 0,
    ) {}

    /** Exact millionths of qtyUnit, encoded as a decimal string for transport. */
    public function qtyMicro(): string
    {
        return $this->quantity.str_repeat('0', 6 - $this->qtyScale);
    }
}
