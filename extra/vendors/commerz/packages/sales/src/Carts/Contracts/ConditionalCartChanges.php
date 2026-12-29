<?php

declare(strict_types=1);

namespace Commerz\Sales\Carts\Contracts;

use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Carts\Data\ChangeQuantity;
use Packman\Attributes\Api;

/** Optimistic-concurrency cart mutations guarded by `CartRows::lockOpen` and expected cart version. */
#[Api(since: '0.1')]
interface ConditionalCartChanges
{
    public function quantity(ChangeQuantity $change): CartView;

    public function pickup(ChangePickup $change): CartView;
}
