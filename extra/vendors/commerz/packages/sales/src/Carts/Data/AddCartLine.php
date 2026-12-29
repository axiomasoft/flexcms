<?php

declare(strict_types=1);

namespace Commerz\Sales\Carts\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Identity\SellableRef;
use Packman\Attributes\Api;

/** Quantity is an integer in 10^(-qtyScale) units. Repeated adds must use the same unit and scale. */
#[Api(since: '0.1')]
final readonly class AddCartLine
{
    public function __construct(
        public CartId $cart,
        public SellableRef $sellable,
        public int $quantity,
        public string $qtyUnit = 'each',
        public int $qtyScale = 0,
    ) {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9._-]{0,31}\z/', $qtyUnit) !== 1) {
            throw new InvalidCommand('qtyUnit', 'must be a unit code of up to 32 characters', 'sales.invalid_quantity');
        }
        if ($qtyScale < 0 || $qtyScale > 6) {
            throw new InvalidCommand('qtyScale', 'must be from 0 to 6', 'sales.invalid_quantity');
        }

        if ($quantity < 1) {
            throw new InvalidCommand('quantity', 'must be at least 1', 'sales.invalid_quantity');
        }
    }
}
