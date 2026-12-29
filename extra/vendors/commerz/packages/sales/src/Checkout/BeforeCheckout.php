<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout;

use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CartLineView;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\CartNotOpen;
use Commerz\Sales\Checkout\Exceptions\CartEmpty;
use Packman\Attributes\Api;

/** An external checkout can take the cart here without placing or converting it locally. */
#[Api(since: '0.1')]
final readonly class BeforeCheckout
{
    public function __construct(private Carts $carts) {}

    /**
     * @template T
     *
     * @param  callable(CartView, list<array{sellable_ref: string, qty_unit: string, QtyMicro: string}>): T  $delegate
     * @return T
     */
    public function dispatch(CartId $id, callable $delegate): mixed
    {
        $cart = $this->carts->find($id);
        if ($cart->state !== CartState::Open) {
            throw new CartNotOpen($id->value, $cart->state->value);
        }
        if ($cart->lines === []) {
            throw new CartEmpty($id->value);
        }

        return $delegate($cart, array_map(static fn (CartLineView $line): array => [
            'sellable_ref' => (string) $line->sellable,
            'qty_unit' => $line->qtyUnit,
            'QtyMicro' => $line->qtyMicro(),
        ], $cart->lines));
    }
}
