<?php

declare(strict_types=1);

namespace Commerz\Sales\Carts\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Packman\Attributes\Api;

/** Selects a validated pickup method and point in a single version-checked mutation. */
#[Api(since: '0.1')]
final readonly class ChangePickup
{
    public function __construct(
        public CartId $cart,
        public int $expectedVersion,
        public PickupChoice $choice,
    ) {
        if ($expectedVersion < 1) {
            throw new InvalidCommand('expectedVersion', 'must be at least 1', 'sales.invalid_delivery_method');
        }
    }
}
