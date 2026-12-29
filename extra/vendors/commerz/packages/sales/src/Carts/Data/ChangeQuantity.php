<?php

declare(strict_types=1);

namespace Commerz\Sales\Carts\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Identity\SellableRef;
use Packman\Attributes\Api;

/** Sets the absolute quantity of a sellable in an open cart only if the cart matches `$expectedVersion`. */
#[Api(since: '0.1')]
final readonly class ChangeQuantity
{
    public function __construct(
        public CartId $cart,
        public int $expectedVersion,
        public SellableRef $sellable,
        public int $quantity,
    ) {
        if ($expectedVersion < 1) {
            throw new InvalidCommand('expectedVersion', 'must be at least 1', 'sales.invalid_quantity');
        }

        if ($quantity < 0) {
            throw new InvalidCommand('quantity', 'must be 0 or greater', 'sales.invalid_quantity');
        }
    }
}
