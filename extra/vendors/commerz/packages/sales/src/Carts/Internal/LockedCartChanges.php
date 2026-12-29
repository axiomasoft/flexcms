<?php

declare(strict_types=1);

namespace Commerz\Sales\Carts\Internal;

use Commerz\Money\Money;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Ports\Delivery\Contracts\CheckedPickup;
use Commerz\Ports\Delivery\Data\Parcel;
use Commerz\Quotes\Exceptions\QuoteFailed;
use Commerz\Sales\Carts\Contracts\ConditionalCartChanges;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Carts\Data\ChangeQuantity;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Common\Internal\CartLineRow;
use Commerz\Sales\Common\Internal\CartLines;
use Commerz\Sales\Common\Internal\CartQuoter;
use Commerz\Sales\Common\Internal\CartRows;
use Commerz\Sales\Common\Internal\SalesCodec;
use Commerz\Time\Contracts\Clock;
use Packman\Attributes\Internal;

/** Version-checked cart mutations executed under `CartRows::lockOpen`. */
#[Internal]
final readonly class LockedCartChanges implements ConditionalCartChanges
{
    public function __construct(
        private Transactions $transactions,
        private CartRows $rows,
        private CartLines $lines,
        private CartQuoter $quoter,
        private Clock $clock,
        private ?CheckedPickup $checkedPickup = null,
    ) {}

    public function quantity(ChangeQuantity $change): CartView
    {
        $snapshot = null;

        if ($change->quantity > 0) {
            $preview = CartRows::assertOpen($this->rows->get($change->cart->value));
            $snapshot = $this->lines->assertPurchasable($preview, $change->sellable);
        }

        return $this->transactions->run(function () use ($change, $snapshot): CartView {
            $cart = $this->rows->lockOpen($change->cart->value);

            if ($cart->version !== $change->expectedVersion) {
                throw new CartChanged($cart->id, $change->expectedVersion, $cart->version);
            }

            $existing = array_find($cart->lines, static fn (CartLineRow $line): bool => $line->sellable->equals($change->sellable));

            if ($change->quantity === 0) {
                if ($existing === null) {
                    return $this->rows->view($cart);
                }

                $this->lines->remove($cart, $existing->id);
                $this->rows->bump($cart);

                return $this->rows->view($this->rows->get($cart->id));
            }

            if ($existing === null) {
                $this->lines->add($cart, $change->sellable, $change->quantity, $snapshot?->sellerRef);
                $this->rows->bump($cart);

                return $this->rows->view($this->rows->get($cart->id));
            }

            if ($existing->quantity === $change->quantity) {
                return $this->rows->view($cart);
            }

            $this->lines->setQuantity($cart, $existing->id, $change->quantity);
            $this->rows->bump($cart);

            return $this->rows->view($this->rows->get($cart->id));
        });
    }

    public function pickup(ChangePickup $change): CartView
    {
        if ($this->checkedPickup === null) {
            throw new QuoteFailed('delivery', 'pickup_unavailable', 'Pickup validation port is not available.');
        }

        $checkedPickup = $this->checkedPickup;

        return $this->transactions->run(function () use ($change, $checkedPickup): CartView {
            $cart = $this->rows->lockOpen($change->cart->value);

            if ($cart->version !== $change->expectedVersion) {
                throw new CartChanged($cart->id, $change->expectedVersion, $cart->version);
            }

            $at = $this->clock->now();
            $weightGrams = 0;
            $value = Money::zero($cart->currency);

            if ($cart->lines !== []) {
                $quoted = $this->quoter->quoteCart($cart, $at, withDelivery: false);
                $weightGrams = CartQuoter::quotedShippingWeight($quoted->quote->lines);
                $goods = $quoted->quote->totals->subtotal->minus($quoted->quote->totals->discountTotal);
                $value = $goods->isNegative() ? Money::zero($cart->currency) : $goods;
            }

            $selected = $checkedPickup->resolve(
                $cart->context($at),
                $change->choice,
                new Parcel($weightGrams, $value),
            );
            $destination = $selected->toDestination($change->choice->recipientName, $change->choice->recipientPhone);

            $changes = [];

            if ($cart->deliveryMethod !== $selected->methodCode) {
                $changes['delivery_method'] = $selected->methodCode;
            }

            $encoded = SalesCodec::pickupPointToJson($destination);
            $current = $cart->pickupPoint === null ? null : SalesCodec::pickupPointToJson($cart->pickupPoint);

            if ($encoded !== $current) {
                $changes['pickup_point'] = $encoded;
            }

            if ($changes !== []) {
                $this->rows->bump($cart, $changes);
            }

            return $this->rows->view($this->rows->get($cart->id));
        });
    }
}
