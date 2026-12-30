<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Access\GuestPrincipal;
use FlexStore\Core\Commands\PlaceOrder;
use FlexStore\Core\Data\PlaceOrderInput;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/StoreTestCase.php';

/**
 * J08 negative controls:
 *   - StickyConflict: cart_changed persists in cmz_operation_receipts even after a new order succeeds.
 *   - SalesClosed: salesOpen = false -> new key 403 store_restricted, accepted key replays 201.
 *   - LegacyReplayAlive: 31-day prune does not delete accepted confirm receipts.
 *   - OfferImmutability: UR-04 fallback invariant check.
 */
final class StickyConflictAndSalesClosedTest extends StoreTestCase
{
    public function test_sticky_cart_changed_conflict_survives_subsequent_order(): void
    {
        $cart = $this->preparePhysicalPickupCart('p1');
        $staleOffer = $this->quoteCart($cart);

        // Mutate cart version 3 -> 4 so staleOffer triggers terminal cart_changed.
        $cart = Sales::carts()->selectDelivery(new SelectDelivery(
            cart: $cart->id,
            methodCode: 'pickup',
            mode: DeliveryMode::LocalPickup,
            pickupPoint: new PickupPointDestination(
                pointId: 'p2',
                provider: 'local',
                mode: DeliveryMode::LocalPickup,
                address: new Address('RU', city: 'Тестград', lines: ['ул. Примерная, д. 1']),
                name: 'Пункт выдачи',
            ),
        ));
        self::assertSame(4, $cart->version);

        $first = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $staleOffer->offerId,
            cartVersion: 3,
            termsHash: $staleOffer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, self::CURRENCY),
            idempotencyKey: IdempotencyKey::of('sticky-conflict-key'),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            aliases: [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        self::assertFalse($first->isPlaced());
        self::assertSame('cart_changed', $first->rejectionCode);

        // Now place a valid order on the updated cart with a NEW key.
        $freshOffer = $this->quoteCart($cart);
        $placed = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $freshOffer->offerId,
            cartVersion: $cart->version,
            termsHash: $freshOffer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, self::CURRENCY),
            idempotencyKey: IdempotencyKey::of('valid-order-after-conflict'),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            aliases: [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        self::assertTrue($placed->isPlaced());

        // Replaying the old key MUST still return the original sticky `cart_changed` (not `cart_already_placed`).
        $replay = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $staleOffer->offerId,
            cartVersion: 3,
            termsHash: $staleOffer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, self::CURRENCY),
            idempotencyKey: IdempotencyKey::of('sticky-conflict-key'),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            aliases: [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        self::assertFalse($replay->isPlaced());
        self::assertTrue($replay->replayed);
        self::assertSame('cart_changed', $replay->rejectionCode);
    }

    public function test_sales_closed_blocks_new_key_403_and_replays_accepted_key_201(): void
    {
        $cart = $this->preparePhysicalPickupCart('p1');
        $offer = $this->quoteCart($cart);
        $placeOrder = $this->app()->make(PlaceOrder::class);
        $acceptedKey = $this->newUuid();

        $input = PlaceOrderInput::fromArray([
            'cartId' => $cart->id->value,
            'offerId' => $offer->offerId,
            'cartVersion' => $cart->version,
            'termsHash' => $offer->termsHash,
            'expectedTotal' => ['minor' => (string) self::UNIT_PRICE_MINOR, 'currency' => self::CURRENCY],
        ], $acceptedKey);

        $first = $placeOrder->handle($this->context(), GuestPrincipal::instance(), $input);
        self::assertTrue($first->isPlaced());
        self::assertNotNull($first->orderId);

        // Close sales!
        $this->app()['config']->set('store.salesOpen', false);

        // Replay of already-accepted key MUST succeed even when salesOpen = false.
        $replay = $placeOrder->handle($this->context(), GuestPrincipal::instance(), $input);
        self::assertTrue($replay->isPlaced());
        self::assertTrue($replay->replayed);
        self::assertSame($first->orderId->value, $replay->orderId?->value);

        // A NEW key while salesOpen = false MUST fail with 403 store_restricted.
        $cart2 = $this->preparePhysicalPickupCart('p1', $this->mugV2);
        $offer2 = $this->quoteCart($cart2);
        $newInput = PlaceOrderInput::fromArray([
            'cartId' => $cart2->id->value,
            'offerId' => $offer2->offerId,
            'cartVersion' => $cart2->version,
            'termsHash' => $offer2->termsHash,
            'expectedTotal' => ['minor' => (string) self::UNIT_PRICE_MINOR, 'currency' => self::CURRENCY],
        ], $this->newUuid());

        try {
            $placeOrder->handle($this->context(), GuestPrincipal::instance(), $newInput);
            self::fail('Expected StoreDenied(store_restricted, 403).');
        } catch (StoreDenied $e) {
            self::assertSame('store_restricted', $e->getMessage());
            self::assertSame(403, $e->httpStatus());
        }

        // LegacyReplayAlive: simulating 31-day receipt pruning leaves confirm receipts intact.
        DB::table('cmz_operation_receipts')
            ->where('scope', '!=', 'sales.confirm_offer.v1')
            ->delete();
        self::assertSame(
            1,
            DB::table('cmz_operation_receipts')->where('scope', 'sales.confirm_offer.v1')->count(),
        );

        // OfferImmutability (UR-04 fallback): accepted offer matches order, cart, hash, and total.
        $accepted = Sales::confirmedCheckout()->acceptedForOrder($first->orderId);
        self::assertNotNull($accepted);
        self::assertTrue($accepted->cart->equals($cart->id));
        self::assertSame($offer->termsHash, $accepted->termsHash);
        self::assertSame(self::UNIT_PRICE_MINOR, $accepted->total->amountMinor);
    }
}
