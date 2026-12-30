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
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/StoreTestCase.php';

/**
 * J08 negative controls:
 *   - TwinPointRejected: identical address & total, different pickupPointId -> 409 quote_changed, 0 reserves.
 *   - SilentRemapRejected: identical terms, different sellable UUID behind alias v1 -> 409 quote_changed, 0 reserves.
 */
final class TwinPointAndSilentRemapTest extends StoreTestCase
{
    public function test_twin_point_with_same_address_and_total_is_rejected_with_quote_changed(): void
    {
        $cart = $this->preparePhysicalPickupCart('p1');
        $offer = $this->quoteCart($cart);

        // Swap to twin pickup point p2: SAME address ("ул. Примерная, д. 1"), SAME rate (0), DIFFERENT pickupPointId.
        Sales::carts()->selectDelivery(new SelectDelivery(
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

        // Verify twin points have distinct internal pickupPointIds while sharing address and rate.
        $otherCart = $this->preparePhysicalPickupCart('p2');
        $otherOffer = $this->quoteCart($otherCart);
        $p2Refs = json_decode((string) DB::table('cmz_checkout_offers')->where('id', $otherOffer->offerId)->value('execution_refs'), true, 16, JSON_THROW_ON_ERROR);
        $p1Refs = json_decode((string) DB::table('cmz_checkout_offers')->where('id', $offer->offerId)->value('execution_refs'), true, 16, JSON_THROW_ON_ERROR);
        self::assertNotSame($p1Refs['pickupPointId'], $p2Refs['pickupPointId'], 'Twin points must have distinct pickupPointIds.');

        // Keep the quoted offer immutable (enforced by cmz_checkout_offers_guard_fn) and pin the mutated cart
        // back to the quoted cart version so confirm() must catch the pickupPointId drift via execution_refs.
        DB::table('cmz_carts')
            ->where('id', $cart->id->value)
            ->update(['version' => $cart->version]);

        $reservesBefore = DB::table('cmz_stock_reservations')->where('state', 'active')->count();
        $ordersBefore = DB::table('cmz_orders')->count();

        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            termsHash: $offer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, self::CURRENCY),
            idempotencyKey: IdempotencyKey::of('twin-point-check-1'),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            aliases: [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));

        self::assertFalse($receipt->isPlaced());
        self::assertSame('quote_changed', $receipt->rejectionCode);
        self::assertSame($reservesBefore, DB::table('cmz_stock_reservations')->where('state', 'active')->count());
        self::assertSame($ordersBefore, DB::table('cmz_orders')->count());
    }

    public function test_silent_remap_behind_alias_v1_is_rejected_with_quote_changed(): void
    {
        $cart = $this->preparePhysicalPickupCart('p1', $this->mugV1);
        $offer = $this->quoteCart($cart, [(string) $this->mugV1 => 'v1']);

        // Silently remap the cart line's sellable_ref to mugV2 while keeping the immutable offer, cart version,
        // and alias 'v1' identical so confirm() must catch the sellableRef drift via execution_refs.
        DB::table('cmz_cart_lines')
            ->where('cart_id', $cart->id->value)
            ->update(['sellable_ref' => (string) $this->mugV2]);

        $reservesBefore = DB::table('cmz_stock_reservations')->where('state', 'active')->count();
        $ordersBefore = DB::table('cmz_orders')->count();

        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            termsHash: $offer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, self::CURRENCY),
            idempotencyKey: IdempotencyKey::of('silent-remap-check-1'),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            aliases: [(string) $this->mugV2 => 'v1'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));

        self::assertFalse($receipt->isPlaced());
        self::assertSame('quote_changed', $receipt->rejectionCode);
        self::assertSame($reservesBefore, DB::table('cmz_stock_reservations')->where('state', 'active')->count());
        self::assertSame($ordersBefore, DB::table('cmz_orders')->count());
    }
}
