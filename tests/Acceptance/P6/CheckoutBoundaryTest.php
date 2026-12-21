<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Listings\Data\UnpublishProduct;
use Commerz\Catalog\Listings\Enums\ListingStatus;
use Commerz\Catalog\Products\Data\ArchiveProduct;
use Commerz\Catalog\Products\Data\UpdateProduct;
use Commerz\Catalog\Products\Enums\ProductStatus;
use Commerz\Catalog\Variants\Data\ArchiveVariant;
use Commerz\Catalog\Variants\Data\RestoreVariant;
use Commerz\Catalog\Variants\Data\VariantId;
use Commerz\Catalog\Variants\Enums\VariantStatus;
use Commerz\Context\CommerceContext;
use Commerz\Errors\IdempotencyConflict;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\Parcel;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\PriceLists\Data\ListPriceLists;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Quotes\Data\DeliverySelection;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Carts\Data\ChangeQuantity;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\CartNotOpen;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\OfferView;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Common\Internal\CartQuoter;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Sales as SalesRoot;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Sales\Orders\Enums\FulfillmentState;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Sales\Orders\Enums\PaymentState;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\DisableMethod;
use Commerz\Shipping\Methods\Data\SetMethodRates;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\PickupPoints\Enums\PickupPointStatus;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Data\ListZones;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

require_once __DIR__ . '/ShopFixture.php';
require_once __DIR__ . '/ObservedPlacement.php';

/**
 * T14 host acceptance suite for Commerz 0.1.20261217 (`f29f9fdecae70edb51129806df8e60106b707f67`).
 *
 * Verifies C7 / J6 boundaries through public Commerz ports on the Store profile:
 * - DeliverySelection mode/pickupPoint propagation & addressless pickup vs courier address requirement;
 * - ConditionalCartChanges optimistic version checks and single-bump pickup selection;
 * - ConfirmedCheckout::quote/confirm/acceptedForOrder, full termsHash + private execution_refs check,
 *   cart version 3 -> 4 conversion, immutable PlacementReceipt replay after cancel/disable;
 * - Refusals at equal total (price, compensated tariff, pickup address, SilentRemap, StickyConflict,
 *   disabled point, offer expiry) with zero side effects;
 * - Deterministic 2-connection PostgreSQL WriterFence/ReaderFence via SaleTermsGuard advisory locks;
 * - 2-process PostgreSQL concurrency races (LastUnit x20, SameKey x20, TwoKeysOneCart x10);
 * - Legacy Checkout::place / Checkout::placeGroup compatibility and PruneOperationsCommand protection.
 */
final class CheckoutBoundaryTest extends TestCase
{
    private const int RACE_RUNS = 20;
    private const int TWO_KEYS_RUNS = 10;

    private static Application $sharedApp;
    private Application $app;
    private ShopFixture $fixture;

    public static function setUpBeforeClass(): void
    {
        self::$sharedApp = ShopFixture::bootApplication();
    }

    protected function setUp(): void
    {
        $this->app = self::$sharedApp;
        ShopFixture::resetDatabase();
        $this->fixture = ShopFixture::build();
    }

    /**
     * @return iterable<string, array{DeliveryMode, string, string, string}>
     */
    public static function pickupModes(): iterable
    {
        yield 'LocalPickup' => [
            DeliveryMode::LocalPickup,
            ShopFixture::LOCAL_PICKUP_METHOD,
            ShopFixture::LOCAL_POINT_CODE,
            'Проезд Макетов, 1',
        ];
        yield 'PickupPoint' => [
            DeliveryMode::PickupPoint,
            ShopFixture::PICKUP_POINT_METHOD,
            ShopFixture::PUDO_POINT_CODE,
            'Проезд Макетов, 2',
        ];
    }

    #[DataProvider('pickupModes')]
    public function test_delivery_selection_and_confirmed_checkout_pickup_lifecycle_and_replay_after_cancel(
        DeliveryMode $mode,
        string $methodCode,
        string $pointCode,
        string $streetLine,
    ): void {
        // 1) DeliverySelection carries optional mode + pickupPoint without breaking legacy positional callers.
        $pointDest = new PickupPointDestination($pointCode, ShopFixture::POINT_PROVIDER, $mode, ShopFixture::pointAddress($streetLine), name: 'Пункт');
        $parcel = new Parcel(400, Money::ofMinor(ShopFixture::UNIT_PRICE_MINOR, ShopFixture::CURRENCY));
        $selection = new DeliverySelection($methodCode, ShopFixture::pointAddress($streetLine), $parcel, $mode, $pointDest);
        self::assertSame($mode, $selection->mode);
        self::assertSame($pointCode, $selection->pickupPoint?->pointId);
        self::assertSame(ShopFixture::POINT_PROVIDER, $selection->pickupPoint?->provider);

        // 2) ConditionalCartChanges enforces expectedVersion and bumps version 1 -> 2 -> 3 in single mutations.
        $cart = Sales::carts()->create(new CreateCart($this->fixture->context()));
        self::assertSame(1, $cart->version);

        $cart = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cart->id, 1, $this->fixture->mugV1, 1));
        self::assertSame(2, $cart->version);

        // Stale version on conditional quantity is rejected with CartChanged.
        $staleRejected = false;
        try {
            Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cart->id, 1, $this->fixture->mugV1, 2));
        } catch (CartChanged) {
            $staleRejected = true;
        }
        self::assertTrue($staleRejected, 'Stale expectedVersion on ConditionalCartChanges::quantity must throw CartChanged.');

        $cart = Sales::conditionalCartChanges()->pickup(new ChangePickup(
            $cart->id,
            2,
            new PickupChoice($methodCode, $mode, ShopFixture::POINT_PROVIDER, $pointCode),
        ));
        self::assertSame(3, $cart->version);
        self::assertNull($cart->shippingAddress);
        self::assertNull($cart->billingAddress);
        self::assertSame($pointCode, $cart->pickupPoint?->pointId);
        self::assertSame($mode, $cart->pickupPoint?->mode);

        // 3) ConfirmedCheckout::quote() persists OfferView with public terms.v1 and keeps private refs in execution_refs only.
        $physicalRef = (string) $this->fixture->mugV1;
        $sellerRef = 'seller:internal-shop1';
        $pickupRecordId = Shipping::pickupPoints()->findView(ShopFixture::POINT_PROVIDER, $pointCode)->id->value;

        $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id,
            expectedVersion: 3,
            scopeRef: 'i1:s1',
            subjectRef: 'guest:a1',
            testMode: true,
            aliases: [$physicalRef => 'v1'],
            sellerRef: $sellerRef,
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));

        self::assertSame(3, $offer->cartVersion);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $offer->total->amountMinor);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $offer->termsHash);
        self::assertSame(3, Sales::carts()->find($cart->id)->version);
        self::assertZeroSideEffects($this->fixture);

        $termsJson = json_encode($offer->terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('"v1"', $termsJson);
        self::assertStringNotContainsString($physicalRef, $termsJson);
        self::assertStringNotContainsString($sellerRef, $termsJson);
        self::assertStringNotContainsString($pickupRecordId, $termsJson);

        $storedRefs = (string) DB::table('cmz_checkout_offers')->where('id', $offer->offerId)->value('execution_refs');
        self::assertStringContainsString($physicalRef, $storedRefs);
        self::assertStringContainsString($sellerRef, $storedRefs);
        self::assertStringContainsString($pickupRecordId, $storedRefs);

        // 4) ConfirmedCheckout::confirm() places order without buyer address, converts cart 3 -> 4, emits single event.
        $keyK1 = IdempotencyKey::of('t14-k1-' . $mode->value);
        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: 3,
            termsHash: $offer->termsHash,
            expectedTotal: $offer->total,
            idempotencyKey: $keyK1,
            scopeRef: 'i1:s1',
            subjectRef: 'guest:a1',
            testMode: true,
            aliases: [$physicalRef => 'v1'],
            sellerRef: $sellerRef,
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));

        self::assertTrue($receipt->isPlaced());
        self::assertFalse($receipt->replayed);
        self::assertTrue($receipt->testMode);
        self::assertSame(3, $receipt->cartVersion);
        self::assertSame(4, $receipt->convertedCartVersion);
        self::assertSame($offer->offerId, $receipt->offerId);
        self::assertSame($offer->termsHash, $receipt->termsHash);
        self::assertNotNull($receipt->orderId);
        self::assertNotNull($receipt->eventId);

        $convertedCart = Sales::carts()->find($cart->id);
        self::assertSame(CartState::Converted, $convertedCart->state);
        self::assertSame(4, $convertedCart->version);

        $stateAfterConfirm = ObservedPlacement::captureState($this->fixture, $convertedCart);
        self::assertSame(1, $stateAfterConfirm['onHand']);
        self::assertSame(1, $stateAfterConfirm['reserved']);
        self::assertSame(0, $stateAfterConfirm['available']);
        self::assertSame(1, $stateAfterConfirm['ordersCount']);
        self::assertSame(1, $stateAfterConfirm['cartPlacementsCount']);
        self::assertSame(1, $stateAfterConfirm['reservationsCount']);
        self::assertSame(1, $stateAfterConfirm['outboxOrderPlacedCount']);

        $outboxEventId = (string) DB::table('cmz_outbox_messages')
            ->where('type', 'sales.order_placed')
            ->value('event_id');
        self::assertSame($receipt->eventId, $outboxEventId);

        $order = Sales::orders()->find($receipt->orderId);
        self::assertSame(OrderState::Placed, $order->state);
        self::assertSame(PaymentState::Unpaid, $order->paymentState);
        self::assertSame(FulfillmentState::Unfulfilled, $order->fulfillmentState);
        self::assertNull($order->shippingAddress);
        self::assertSame($mode, $order->delivery?->mode);
        self::assertSame($pointCode, $order->delivery?->pickupPoint?->pointId);
        self::assertSame([$streetLine], $order->delivery?->pickupPoint?->address->lines);

        // 5) Mutate/disable point, disable method, and cancel order: acceptedForOrder and K1 replay remain immutable!
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            ShopFixture::POINT_PROVIDER,
            $pointCode,
            LocalizedText::of('ru', 'Пункт Изменённый'),
            ShopFixture::pointAddress('Проезд Другой, 99'),
            $mode,
        ));
        Shipping::pickupPoints()->disable(ShopFixture::POINT_PROVIDER, $pointCode);
        Shipping::methods()->disable(new DisableMethod(
            $mode === DeliveryMode::LocalPickup ? $this->fixture->localPickupMethodId : $this->fixture->pickupPointMethodId,
        ));

        $cancelled = Sales::orders()->cancel(new CancelOrder($receipt->orderId, CancelReason::Customer));
        self::assertSame(OrderState::Cancelled, $cancelled->state);
        $afterCancelStock = Inventory::stock()->level($this->fixture->mugV1Item, $this->fixture->locationId);
        self::assertSame(1, $afterCancelStock->onHand);
        self::assertSame(0, $afterCancelStock->reserved);
        self::assertSame(1, $afterCancelStock->available);

        $accepted = Sales::confirmedCheckout()->acceptedForOrder($receipt->orderId);
        self::assertNotNull($accepted);
        self::assertSame($offer->offerId, $accepted->offerId);
        self::assertSame($offer->termsHash, $accepted->termsHash);
        self::assertSame(3, $accepted->cartVersion);
        $acceptedJson = json_encode($accepted->terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString($streetLine, $acceptedJson);
        self::assertStringNotContainsString($physicalRef, $acceptedJson);
        self::assertStringNotContainsString($sellerRef, $acceptedJson);

        $replayed = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: 3,
            termsHash: $offer->termsHash,
            expectedTotal: $offer->total,
            idempotencyKey: $keyK1,
            scopeRef: 'i1:s1',
            subjectRef: 'guest:a1',
            testMode: true,
            aliases: [$physicalRef => 'v1'],
            sellerRef: $sellerRef,
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        self::assertTrue($replayed->isPlaced());
        self::assertTrue($replayed->replayed);
        self::assertSame($receipt->orderId->value, $replayed->orderId?->value);
        self::assertSame($receipt->eventId, $replayed->eventId);
        self::assertSame(3, $replayed->cartVersion);
        self::assertSame(4, $replayed->convertedCartVersion);
        self::assertSame(0, Inventory::stock()->level($this->fixture->mugV1Item, $this->fixture->locationId)->reserved);

        // 6) Same key K1 with mutated input throws IdempotencyConflict.
        $conflictThrown = false;
        try {
            Sales::confirmedCheckout()->confirm(new ConfirmOffer(
                cart: $cart->id,
                offerId: $offer->offerId,
                cartVersion: 3,
                termsHash: $offer->termsHash,
                expectedTotal: Money::ofMinor(ShopFixture::UNIT_PRICE_MINOR - 1, ShopFixture::CURRENCY),
                idempotencyKey: $keyK1,
                scopeRef: 'i1:s1',
                subjectRef: 'guest:a1',
                testMode: true,
                aliases: [$physicalRef => 'v1'],
                sellerRef: $sellerRef,
                saleTermsVersion: 'demo-1',
                rulesVersion: 'retail-1',
            ));
        } catch (IdempotencyConflict $e) {
            $conflictThrown = true;
            self::assertSame('common.idempotency_conflict', $e->code());
        }
        self::assertTrue($conflictThrown, 'Same key with different expectedTotal must throw IdempotencyConflict.');

        // 7) New key on already-converted cart returns sticky cart_already_placed without reserving stock.
        $secondKeyReceipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: 3,
            termsHash: $offer->termsHash,
            expectedTotal: $offer->total,
            idempotencyKey: IdempotencyKey::of('t14-k3-converted-' . $mode->value),
            scopeRef: 'i1:s1',
            subjectRef: 'guest:a1',
            testMode: true,
            aliases: [$physicalRef => 'v1'],
            sellerRef: $sellerRef,
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        self::assertFalse($secondKeyReceipt->isPlaced());
        self::assertSame('cart_already_placed', $secondKeyReceipt->rejectionCode);
        self::assertSame(1, (int) DB::table('cmz_orders')->count());
        self::assertSame(0, Inventory::stock()->level($this->fixture->mugV1Item, $this->fixture->locationId)->reserved);
    }

    public function test_confirm_rejects_equal_total_mutations_silent_remap_sticky_conflict_and_expiry(): void
    {
        $retailList = Pricing::priceLists()->list(new ListPriceLists)->items[0];
        $ruZone = Shipping::zones()->list(new ListZones)->items[0];
        $rub = Currency::of(ShopFixture::CURRENCY);

        // (a) Price changed between quote and confirm -> quote_changed, 0 side effects.
        [$cartA, $offerA] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:price');
        Pricing::prices()->set(new SetPrice($retailList->id, $this->fixture->mugV1, Money::of('1300.00', ShopFixture::CURRENCY)));
        $priceDrift = $this->confirmOffer($cartA, $offerA, 't14-price-drift', 'i1:s1', 'guest:price');
        self::assertFalse($priceDrift->isPlaced());
        self::assertSame('quote_changed', $priceDrift->rejectionCode);
        self::assertZeroSideEffects($this->fixture);

        // Restore price to 1299.00.
        Pricing::prices()->set(new SetPrice($retailList->id, $this->fixture->mugV1, Money::of('1299.00', ShopFixture::CURRENCY)));

        // (b) Compensated price (-10 RUB) + delivery tariff (+10 RUB) keeping total identical (1299.00 RUB) -> quote_changed!
        [$cartB, $offerB] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:compensated');
        Pricing::prices()->set(new SetPrice($retailList->id, $this->fixture->mugV1, Money::of('1289.00', ShopFixture::CURRENCY)));
        Shipping::methods()->setRates(new SetMethodRates($this->fixture->localPickupMethodId, [
            new ZoneRate($ruZone->id, $rub, new RateSpec('flat', ['amount' => Money::of('10.00', ShopFixture::CURRENCY)]), taxIncluded: true),
        ]));
        $reQuotedCheck = Sales::carts()->quote($cartB->id);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $reQuotedCheck->total->amountMinor, 'Compensated price+tariff must keep total equal at 129900.');

        $compReceipt = $this->confirmOffer($cartB, $offerB, 't14-compensated-equal-total', 'i1:s1', 'guest:compensated');
        self::assertFalse($compReceipt->isPlaced());
        self::assertSame('quote_changed', $compReceipt->rejectionCode);
        self::assertZeroSideEffects($this->fixture);

        // Restore price and zero pickup rate.
        Pricing::prices()->set(new SetPrice($retailList->id, $this->fixture->mugV1, Money::of('1299.00', ShopFixture::CURRENCY)));
        Shipping::methods()->setRates(new SetMethodRates($this->fixture->localPickupMethodId, [
            new ZoneRate($ruZone->id, $rub, new RateSpec('flat', ['amount' => Money::of('0.00', ShopFixture::CURRENCY)]), taxIncluded: true),
        ]));

        // (c) Pickup point address changed keeping total identical -> quote_changed!
        [$cartC, $offerC] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:point-addr');
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            ShopFixture::POINT_PROVIDER,
            ShopFixture::LOCAL_POINT_CODE,
            LocalizedText::of('ru', 'Пункт 1'),
            ShopFixture::pointAddress('Проезд Макетов, 2'),
            DeliveryMode::LocalPickup,
            openingHours: '10–18',
        ));
        $addrReceipt = $this->confirmOffer($cartC, $offerC, 't14-point-addr-changed', 'i1:s1', 'guest:point-addr');
        self::assertFalse($addrReceipt->isPlaced());
        self::assertSame('quote_changed', $addrReceipt->rejectionCode);
        self::assertZeroSideEffects($this->fixture);

        // (d) SilentRemap: identical public terms & total, different private sellerRef -> quote_changed!
        $cartD = $this->createPickupCart();
        $offerD = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cartD->id,
            expectedVersion: $cartD->version,
            scopeRef: 'i1:s1',
            subjectRef: 'guest:remap',
            testMode: true,
            aliases: [(string) $this->fixture->mugV1 => 'v1'],
            sellerRef: 'seller:original-1',
        ));
        $remapReceipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cartD->id,
            offerId: $offerD->offerId,
            cartVersion: $cartD->version,
            termsHash: $offerD->termsHash,
            expectedTotal: $offerD->total,
            idempotencyKey: IdempotencyKey::of('t14-silent-remap'),
            scopeRef: 'i1:s1',
            subjectRef: 'guest:remap',
            testMode: true,
            aliases: [(string) $this->fixture->mugV1 => 'v1'],
            sellerRef: 'seller:remapped-2',
        ));
        self::assertFalse($remapReceipt->isPlaced());
        self::assertSame('quote_changed', $remapReceipt->rejectionCode);
        self::assertZeroSideEffects($this->fixture);

        // (e) Pickup point disabled between quote and confirm -> pickup_unavailable!
        [$cartE, $offerE] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:disabled-pt');
        Shipping::pickupPoints()->disable(ShopFixture::POINT_PROVIDER, ShopFixture::LOCAL_POINT_CODE);
        $disabledReceipt = $this->confirmOffer($cartE, $offerE, 't14-disabled-point', 'i1:s1', 'guest:disabled-pt');
        self::assertFalse($disabledReceipt->isPlaced());
        self::assertSame('pickup_unavailable', $disabledReceipt->rejectionCode);
        self::assertZeroSideEffects($this->fixture);
        Shipping::pickupPoints()->enable(ShopFixture::POINT_PROVIDER, ShopFixture::LOCAL_POINT_CODE);

        // (f) Offer expired at boundary (expires_at <= now) -> offer_expired!
        [$cartExp, $offerExp] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:expired');
        DB::table('cmz_checkout_offers')
            ->where('id', $offerExp->offerId)
            ->update([
                'issued_at' => now('UTC')->subMinutes(30),
                'expires_at' => now('UTC')->subSecond(),
            ]);
        $expiredReceipt = $this->confirmOffer($cartExp, $offerExp, 't14-offer-expired', 'i1:s1', 'guest:expired');
        self::assertFalse($expiredReceipt->isPlaced());
        self::assertSame('offer_expired', $expiredReceipt->rejectionCode);
        self::assertZeroSideEffects($this->fixture);

        // (g) Courier without buyer shippingAddress remains forbidden on both quote and place.
        $courierCart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        Sales::carts()->selectDelivery(new SelectDelivery(
            $courierCart->id,
            ShopFixture::COURIER_METHOD,
            DeliveryMode::Shipping,
        ));
        $courierQuoteBlocked = false;
        try {
            Sales::confirmedCheckout()->quote(new QuoteOffer(
                cart: $courierCart->id,
                expectedVersion: Sales::carts()->find($courierCart->id)->version,
                scopeRef: 'i1:s1',
                subjectRef: 'guest:courier',
                testMode: true,
            ));
        } catch (ShippingAddressRequired $e) {
            $courierQuoteBlocked = true;
            self::assertSame('sales.shipping_address_required', $e->code());
        }
        self::assertTrue($courierQuoteBlocked, 'Courier delivery without shippingAddress must remain blocked.');
        self::assertZeroSideEffects($this->fixture);

        // (h) StickyConflict + equal-total variant swap (v1 -> v2 at 1299.00 RUB):
        //     stale confirm returns cart_changed, re-quote & confirm places v2, replaying stale key still returns cart_changed!
        [$cartS, $offerS] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:sticky');
        $vAfterRemove = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cartS->id, $cartS->version, $this->fixture->mugV1, 0));
        $vSwapped = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cartS->id, $vAfterRemove->version, $this->fixture->mugV2, 1));
        self::assertSame($cartS->version + 2, $vSwapped->version);

        $staleKey = 't14-sticky-stale';
        $staleReject = $this->confirmOffer($cartS, $offerS, $staleKey, 'i1:s1', 'guest:sticky');
        self::assertFalse($staleReject->isPlaced());
        self::assertSame('cart_changed', $staleReject->rejectionCode);
        self::assertZeroSideEffects($this->fixture);

        $freshOffer = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cartS->id,
            expectedVersion: $vSwapped->version,
            scopeRef: 'i1:s1',
            subjectRef: 'guest:sticky',
            testMode: true,
        ));
        $placedV2 = $this->confirmOffer($vSwapped, $freshOffer, 't14-sticky-fresh', 'i1:s1', 'guest:sticky');
        self::assertTrue($placedV2->isPlaced());
        self::assertSame(1, (int) DB::table('cmz_orders')->count());
        self::assertSame(0, Inventory::stock()->level($this->fixture->mugV1Item, $this->fixture->locationId)->reserved);
        self::assertSame(1, Inventory::stock()->level($this->fixture->mugV2Item, $this->fixture->locationId)->reserved);

        // Replay staleKey after placement -> MUST keep original cart_changed, NOT cart_already_placed!
        $staleReplay = $this->confirmOffer($cartS, $offerS, $staleKey, 'i1:s1', 'guest:sticky');
        self::assertFalse($staleReplay->isPlaced());
        self::assertTrue($staleReplay->replayed);
        self::assertSame('cart_changed', $staleReplay->rejectionCode);
    }

    public function test_writer_fence_and_reader_fence_across_two_pg_connections(): void
    {
        $retailList = Pricing::priceLists()->list(new ListPriceLists)->items[0];
        $v1Ref = (string) $this->fixture->mugV1;

        // 1) Shared holder blocks price update until commit.
        $priceFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT amount_minor FROM cmz_prices WHERE sellable_ref = '{$v1Ref}' LIMIT 1",
            action: fn () => Pricing::prices()->set(new SetPrice($retailList->id, $this->fixture->mugV1, Money::of('1400.00', ShopFixture::CURRENCY))),
        );
        self::assertTrue($priceFence['sawWaiter'], 'Pricing::prices()->set must wait on SaleTermsGuard::exclusive().');
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, (int) $priceFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($priceFence['committedAtUs'], $priceFence['actionFinishedAtUs']);

        // 2) Shared holder blocks inserting a new higher-priority price list (N12 phantom price list fence).
        $newListFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT count(*) FROM cmz_price_lists WHERE code = 'vip_priority'",
            action: fn () => Pricing::priceLists()->create(new CreatePriceList('vip_priority', 'VIP Priority', Currency::of(ShopFixture::CURRENCY), [$this->fixture->channelId], priority: 500)),
        );
        self::assertTrue($newListFence['sawWaiter'], 'Pricing::priceLists()->create must wait on SaleTermsGuard::exclusive().');
        self::assertSame(0, (int) $newListFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($newListFence['committedAtUs'], $newListFence['actionFinishedAtUs']);

        // 3) Shared holder blocks pickup point disable until commit.
        $pointFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT status FROM cmz_shipping_pickup_points WHERE provider = 'local' AND code = 'p1'",
            action: static fn () => Shipping::pickupPoints()->disable(ShopFixture::POINT_PROVIDER, ShopFixture::LOCAL_POINT_CODE),
        );
        self::assertTrue($pointFence['sawWaiter'], 'Shipping::pickupPoints()->disable must wait on SaleTermsGuard::exclusive().');
        self::assertSame('active', $pointFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($pointFence['committedAtUs'], $pointFence['actionFinishedAtUs']);
        self::assertSame(PickupPointStatus::Disabled, Shipping::pickupPoints()->findView(ShopFixture::POINT_PROVIDER, ShopFixture::LOCAL_POINT_CODE)->status);
        Shipping::pickupPoints()->enable(ShopFixture::POINT_PROVIDER, ShopFixture::LOCAL_POINT_CODE);

        // 4) Shared holder blocks listing unpublish until commit.
        $productId = Catalog::products()->findByHandle('mug')->id;
        $listingFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT status FROM cmz_listings WHERE product_id = '{$productId->value}' AND channel_id = '{$this->fixture->channelId->value}'",
            action: fn () => Catalog::listings()->unpublish(new UnpublishProduct($productId, $this->fixture->channelId)),
        );
        self::assertTrue($listingFence['sawWaiter'], 'Catalog::listings()->unpublish must wait on SaleTermsGuard::exclusive().');
        self::assertSame(ListingStatus::Published->value, $listingFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($listingFence['committedAtUs'], $listingFence['actionFinishedAtUs']);

        // Re-publish and reset price to 1299.00 for subsequent fence checks.
        Catalog::listings()->publish(new PublishProduct($productId, $this->fixture->channelId));
        Pricing::prices()->set(new SetPrice($retailList->id, $this->fixture->mugV1, Money::of('1299.00', ShopFixture::CURRENCY)));

        // 5) Shared holder blocks Catalog::products()->update() until commit.
        $productUpdateFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT status FROM cmz_products WHERE id = '{$productId->value}'",
            action: fn () => Catalog::products()->update(new UpdateProduct($productId, status: ProductStatus::Draft)),
        );
        self::assertTrue($productUpdateFence['sawWaiter'], 'Catalog::products()->update must wait on SaleTermsGuard::exclusive().');
        self::assertSame(ProductStatus::Active->value, $productUpdateFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($productUpdateFence['committedAtUs'], $productUpdateFence['actionFinishedAtUs']);
        self::assertSame(ProductStatus::Draft, Catalog::products()->find($productId)->status);
        Catalog::products()->update(new UpdateProduct($productId, status: ProductStatus::Active));

        // 6) Shared holder blocks Catalog::variants()->archive() and restore() (changeStatus) until commit.
        $variantId = new VariantId($this->fixture->mugV1->id);
        $variantArchiveFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT status FROM cmz_variants WHERE id = '{$variantId->value}'",
            action: static fn () => Catalog::variants()->archive(new ArchiveVariant($variantId)),
        );
        self::assertTrue($variantArchiveFence['sawWaiter'], 'Catalog::variants()->archive (changeStatus) must wait on SaleTermsGuard::exclusive().');
        self::assertSame(VariantStatus::Active->value, $variantArchiveFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($variantArchiveFence['committedAtUs'], $variantArchiveFence['actionFinishedAtUs']);
        self::assertSame(VariantStatus::Archived, Catalog::variants()->find($variantId)->status);

        $variantRestoreFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT status FROM cmz_variants WHERE id = '{$variantId->value}'",
            action: static fn () => Catalog::variants()->restore(new RestoreVariant($variantId)),
        );
        self::assertTrue($variantRestoreFence['sawWaiter'], 'Catalog::variants()->restore (changeStatus) must wait on SaleTermsGuard::exclusive().');
        self::assertSame(VariantStatus::Archived->value, $variantRestoreFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($variantRestoreFence['committedAtUs'], $variantRestoreFence['actionFinishedAtUs']);
        self::assertSame(VariantStatus::Active, Catalog::variants()->find($variantId)->status);

        // 7) ReaderFence: Connection A holds exclusive() and disables p1; Connection B runs confirm(), waits on shared(), sees disabled point -> pickup_unavailable!
        [$cart, $offer] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:reader-fence');
        $confirmFence = $this->runTwoConnectionFence(
            holderMode: 'exclusive',
            verifySql: 'SELECT count(*) FROM cmz_orders',
            action: fn () => $this->confirmOffer($cart, $offer, 't14-reader-fence-point', 'i1:s1', 'guest:reader-fence'),
            holderMutationSql: "UPDATE cmz_shipping_pickup_points SET status = 'disabled' WHERE provider = 'local' AND code = 'p1'",
        );
        /** @var PlacementReceipt $fenceReceipt */
        $fenceReceipt = $confirmFence['actionResult'];
        self::assertInstanceOf(PlacementReceipt::class, $fenceReceipt);
        self::assertTrue($confirmFence['sawWaiter'], 'ConfirmedCheckout::confirm() must wait on SaleTermsGuard::shared().');
        self::assertSame(0, (int) $confirmFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($confirmFence['committedAtUs'], $confirmFence['actionFinishedAtUs']);
        self::assertFalse($fenceReceipt->isPlaced());
        self::assertSame('pickup_unavailable', $fenceReceipt->rejectionCode);
        self::assertZeroSideEffects($this->fixture);

        // 8) Shared holder blocks Catalog::products()->archive() until commit (irreversible, so run last).
        $productArchiveFence = $this->runTwoConnectionFence(
            holderMode: 'shared',
            verifySql: "SELECT status FROM cmz_products WHERE id = '{$productId->value}'",
            action: static fn () => Catalog::products()->archive(new ArchiveProduct($productId)),
        );
        self::assertTrue($productArchiveFence['sawWaiter'], 'Catalog::products()->archive must wait on SaleTermsGuard::exclusive().');
        self::assertSame(ProductStatus::Active->value, $productArchiveFence['observedBeforeCommit']);
        self::assertGreaterThanOrEqual($productArchiveFence['committedAtUs'], $productArchiveFence['actionFinishedAtUs']);
        self::assertSame(ProductStatus::Archived, Catalog::products()->find($productId)->status);
    }

    public function test_two_process_confirmed_checkout_races_last_unit_same_key_and_two_keys_one_cart(): void
    {
        // A) Last-unit race across 20 runs: 2 carts, 2 keys, 1 stock unit, alternating worker order.
        $w1Wins = 0;
        for ($run = 1; $run <= self::RACE_RUNS; $run++) {
            ShopFixture::resetDatabase();
            $fixture = ShopFixture::build();
            $this->fixture = $fixture;

            [$cartA, $offerA] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:a');
            [$cartB, $offerB] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:b');

            $specA = $this->workerPayload('1', $cartA, $offerA, "t14-last-unit-{$run}-A", 'i1:s1', 'guest:a');
            $specB = $this->workerPayload('2', $cartB, $offerB, "t14-last-unit-{$run}-B", 'i1:s1', 'guest:b');

            if (($run % 2) === 0) {
                $specA['workerId'] = '2';
                $specB['workerId'] = '1';
                [$r1, $r2] = $this->runConfirmBarrierPair($specB, $specA);
            } else {
                [$r1, $r2] = $this->runConfirmBarrierPair($specA, $specB);
            }

            self::assertNotSame($r1['pgPid'], $r2['pgPid'], "LastUnit run {$run}: distinct PG PIDs required.");
            self::assertGreaterThan(0.0, self::overlapMs($r1, $r2), "LastUnit run {$run}: workers must overlap.");
            self::assertSame('ok', $r1['outcome'], "LastUnit run {$run} w1 error: " . ($r1['exceptionMessage'] ?? ''));
            self::assertSame('ok', $r2['outcome'], "LastUnit run {$run} w2 error: " . ($r2['exceptionMessage'] ?? ''));

            $statuses = [$r1['status'], $r2['status']];
            sort($statuses);
            self::assertSame([PlacementReceipt::STATUS_PLACED, PlacementReceipt::STATUS_REJECTED], $statuses, "LastUnit run {$run}: expected 1 placed + 1 rejected.");

            $winner = $r1['status'] === PlacementReceipt::STATUS_PLACED ? $r1 : $r2;
            $loser = $r1['status'] === PlacementReceipt::STATUS_REJECTED ? $r1 : $r2;
            if ($winner['workerId'] === '1') {
                $w1Wins++;
            }

            self::assertSame('insufficient_stock', $loser['rejectionCode'], "LastUnit run {$run}: loser must get insufficient_stock.");
            self::assertSame(3, $winner['cartVersion']);
            self::assertSame(4, $winner['convertedCartVersion']);
            self::assertNotNull($winner['orderId']);
            self::assertNotNull($winner['eventId']);

            $winnerCart = Sales::carts()->find(new CartId($winner['cartId']));
            $loserCart = Sales::carts()->find(new CartId($loser['cartId']));
            self::assertSame(CartState::Converted, $winnerCart->state);
            self::assertSame(4, $winnerCart->version);
            self::assertSame(CartState::Open, $loserCart->state);
            self::assertSame(3, $loserCart->version);

            $state = ObservedPlacement::captureState($fixture);
            self::assertSame(1, $state['onHand']);
            self::assertSame(1, $state['reserved']);
            self::assertSame(0, $state['available']);
            self::assertSame(1, $state['ordersCount']);
            self::assertSame(1, $state['cartPlacementsCount']);
            self::assertSame(1, $state['reservationsCount']);
            self::assertSame(1, $state['outboxOrderPlacedCount']);
        }
        self::assertGreaterThanOrEqual(0, $w1Wins);

        // B) Same-key concurrent race across 20 runs: 1 cart, 2 processes sending identical K1.
        for ($run = 1; $run <= self::RACE_RUNS; $run++) {
            ShopFixture::resetDatabase();
            $fixture = ShopFixture::build();
            $this->fixture = $fixture;

            [$cart, $offer] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:same-key');
            $key = "t14-same-key-{$run}";
            $w1 = $this->workerPayload('1', $cart, $offer, $key, 'i1:s1', 'guest:same-key');
            $w2 = $this->workerPayload('2', $cart, $offer, $key, 'i1:s1', 'guest:same-key');

            [$r1, $r2] = $this->runConfirmBarrierPair($w1, $w2);

            self::assertNotSame($r1['pgPid'], $r2['pgPid'], "SameKey run {$run}: distinct PG PIDs required.");
            self::assertGreaterThan(0.0, self::overlapMs($r1, $r2), "SameKey run {$run}: workers must overlap.");
            self::assertSame('ok', $r1['outcome'], "SameKey run {$run} w1 error: " . ($r1['exceptionMessage'] ?? ''));
            self::assertSame('ok', $r2['outcome'], "SameKey run {$run} w2 error: " . ($r2['exceptionMessage'] ?? ''));
            self::assertSame(PlacementReceipt::STATUS_PLACED, $r1['status']);
            self::assertSame(PlacementReceipt::STATUS_PLACED, $r2['status']);
            self::assertSame($r1['orderId'], $r2['orderId']);
            self::assertSame($r1['eventId'], $r2['eventId']);
            self::assertSame(3, $r1['cartVersion']);
            self::assertSame(3, $r2['cartVersion']);
            self::assertSame(4, $r1['convertedCartVersion']);
            self::assertSame(4, $r2['convertedCartVersion']);

            $convertedCart = Sales::carts()->find($cart->id);
            self::assertSame(CartState::Converted, $convertedCart->state);
            self::assertSame(4, $convertedCart->version);

            $state = ObservedPlacement::captureState($fixture, $convertedCart);
            self::assertSame(1, $state['ordersCount']);
            self::assertSame(1, $state['cartPlacementsCount']);
            self::assertSame(1, $state['reservationsCount']);
            self::assertSame(1, $state['outboxOrderPlacedCount']);
            self::assertSame(1, $state['reserved']);
            self::assertSame(0, $state['available']);
        }

        // C) Two distinct keys (K1 & K3) racing on the same cart across 10 runs.
        for ($run = 1; $run <= self::TWO_KEYS_RUNS; $run++) {
            ShopFixture::resetDatabase();
            $fixture = ShopFixture::build();
            $this->fixture = $fixture;

            [$cart, $offer] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:two-keys');
            $w1 = $this->workerPayload('1', $cart, $offer, "t14-two-keys-{$run}-K1", 'i1:s1', 'guest:two-keys');
            $w2 = $this->workerPayload('2', $cart, $offer, "t14-two-keys-{$run}-K3", 'i1:s1', 'guest:two-keys');

            [$r1, $r2] = $this->runConfirmBarrierPair($w1, $w2);

            self::assertNotSame($r1['pgPid'], $r2['pgPid']);
            self::assertGreaterThan(0.0, self::overlapMs($r1, $r2));
            self::assertSame('ok', $r1['outcome'], "TwoKeys run {$run} w1 error: " . ($r1['exceptionMessage'] ?? ''));
            self::assertSame('ok', $r2['outcome'], "TwoKeys run {$run} w2 error: " . ($r2['exceptionMessage'] ?? ''));

            $statuses = [$r1['status'], $r2['status']];
            sort($statuses);
            self::assertSame([PlacementReceipt::STATUS_PLACED, PlacementReceipt::STATUS_REJECTED], $statuses);

            $loser = $r1['status'] === PlacementReceipt::STATUS_REJECTED ? $r1 : $r2;
            self::assertSame('cart_already_placed', $loser['rejectionCode']);

            $state = ObservedPlacement::captureState($fixture, Sales::carts()->find($cart->id));
            self::assertSame(1, $state['ordersCount']);
            self::assertSame(1, $state['reservationsCount']);
            self::assertSame(1, $state['outboxOrderPlacedCount']);
            self::assertSame(4, $state['cartVersion']);
        }
    }

    public function test_legacy_place_and_place_group_compatibility_and_prune_protection(): void
    {
        // 1) Legacy Checkout::place() works on pickup without buyer address, preserves cart version on convert, and replays.
        $legacyCart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $legacyCart = $this->fixture->selectLocalPickup($legacyCart->id);
        $versionBeforeLegacyPlace = $legacyCart->version;
        $legacyQuote = Sales::carts()->quote($legacyCart->id);
        $legacyKey = IdempotencyKey::of('t14-legacy-place');

        $legacyOrder = Sales::checkout()->place(new PlaceOrder($legacyCart->id, $legacyQuote->total, $legacyKey));
        $afterLegacyCart = Sales::carts()->find($legacyCart->id);
        self::assertSame(CartState::Converted, $afterLegacyCart->state);
        self::assertSame($versionBeforeLegacyPlace, $afterLegacyCart->version, 'Legacy Checkout::place() must preserve cart version on convert.');
        self::assertNull(Sales::confirmedCheckout()->acceptedForOrder($legacyOrder->id), 'Legacy order without offer returns null from acceptedForOrder.');

        $legacyReplay = Sales::checkout()->place(new PlaceOrder($legacyCart->id, $legacyQuote->total, $legacyKey));
        self::assertTrue($legacyReplay->id->equals($legacyOrder->id));

        // Mutating converted legacy cart is rejected.
        $editBlocked = false;
        try {
            Sales::carts()->addLine(new AddCartLine($legacyCart->id, $this->fixture->mugV2, 1));
        } catch (CartNotOpen) {
            $editBlocked = true;
        }
        self::assertTrue($editBlocked, 'Editing a converted legacy cart must throw CartNotOpen.');

        // 2) Legacy Checkout::placeGroup() works on seller-tagged pickup cart, preserves cart version, and replays same groupId/orderIds.
        $originalSellables = $this->app->make(Sellables::class);
        $this->app->instance(Sellables::class, new class($originalSellables) implements Sellables
        {
            public function __construct(private readonly Sellables $inner) {}

            public function resolve(SellableRef $ref, CommerceContext $context): SellableSnapshot
            {
                return $this->withSeller($this->inner->resolve($ref, $context));
            }

            public function resolveMany(array $refs, CommerceContext $context): array
            {
                $resolved = [];
                foreach ($this->inner->resolveMany($refs, $context) as $key => $snap) {
                    $resolved[$key] = $this->withSeller($snap);
                }

                return $resolved;
            }

            private function withSeller(SellableSnapshot $snap): SellableSnapshot
            {
                return new SellableSnapshot(
                    ref: $snap->ref,
                    sku: $snap->sku,
                    name: $snap->name,
                    kind: $snap->kind,
                    requiresShipping: $snap->requiresShipping,
                    purchasable: $snap->purchasable,
                    unavailableReason: $snap->unavailableReason,
                    options: $snap->options,
                    basePrice: $snap->basePrice,
                    taxClass: $snap->taxClass,
                    weightGrams: $snap->weightGrams,
                    attributes: $snap->attributes,
                    categories: $snap->categories,
                    quantityStepPolicy: $snap->quantityStepPolicy,
                    unitPrice: $snap->unitPrice,
                    hsCode: $snap->hsCode,
                    originCountryCode: $snap->originCountryCode,
                    material: $snap->material,
                    customsDescription: $snap->customsDescription,
                    sellerRef: $snap->sellerRef ?? SellerRef::of('seller', 'seller1'),
                );
            }
        });
        foreach ([CartQuoter::class, Carts::class, Checkout::class, SalesRoot::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        Sales::clearResolvedInstances();

        try {
            $groupCart = $this->fixture->createCartWithItem($this->fixture->mugV2, 1);
            $groupCart = $this->fixture->selectLocalPickup($groupCart->id);
            $versionBeforeGroup = $groupCart->version;
            $groupQuote = Sales::carts()->quote($groupCart->id);
            $groupKey = IdempotencyKey::of('t14-legacy-group');

            $placedGroup = Sales::checkout()->placeGroup(new PlaceOrder($groupCart->id, $groupQuote->total, $groupKey));
            self::assertNotEmpty($placedGroup->groupId);
            self::assertCount(1, $placedGroup->orders);
            self::assertSame($versionBeforeGroup, Sales::carts()->find($groupCart->id)->version);

            $replayedGroup = Sales::checkout()->placeGroup(new PlaceOrder($groupCart->id, $groupQuote->total, $groupKey));
            self::assertSame($placedGroup->groupId, $replayedGroup->groupId);
            self::assertSame($placedGroup->orders[0]->id->value, $replayedGroup->orders[0]->id->value);
        } finally {
            $this->app->instance(Sellables::class, $originalSellables);
            foreach ([CartQuoter::class, Carts::class, Checkout::class, SalesRoot::class] as $abstract) {
                $this->app->forgetInstance($abstract);
            }
            Sales::clearResolvedInstances();
        }

        // 3) Prune protection: clean fixture -> create 1 confirmed placed receipt, 1 confirmed rejected receipt, 1 legacy receipt.
        ShopFixture::resetDatabase();
        $this->fixture = ShopFixture::build();

        [$cartOk, $offerOk] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:prune-ok');
        $kPlaced = 't14-prune-placed';
        $placed = $this->confirmOffer($cartOk, $offerOk, $kPlaced, 'i1:s1', 'guest:prune-ok');
        self::assertTrue($placed->isPlaced());
        self::assertNotNull($placed->orderId);

        // Create a rejected confirm receipt (insufficient_stock since mugV1 is already reserved).
        [$cartRej, $offerRej] = $this->prepareQuotedLocalPickupCart('i1:s1', 'guest:prune-rej');
        $kRejected = 't14-prune-rejected';
        $rejected = $this->confirmOffer($cartRej, $offerRej, $kRejected, 'i1:s1', 'guest:prune-rej');
        self::assertFalse($rejected->isPlaced());
        self::assertSame('insufficient_stock', $rejected->rejectionCode);

        // Create a legacy Checkout::place receipt on mugV2.
        $legCart = $this->fixture->createCartWithItem($this->fixture->mugV2, 1);
        $legCart = $this->fixture->selectLocalPickup($legCart->id);
        $legQuote = Sales::carts()->quote($legCart->id);
        $kLegacy = 't14-prune-legacy';
        Sales::checkout()->place(new PlaceOrder($legCart->id, $legQuote->total, IdempotencyKey::of($kLegacy)));

        // Age all receipts to 31 days (> default receipt_ttl_days=30) and run commerz:operations:prune.
        DB::table('cmz_operation_receipts')->update(['created_at' => now('UTC')->subDays(31)]);
        $exitCode = Artisan::call('commerz:operations:prune');
        self::assertSame(0, $exitCode);

        // Successful confirm_offer receipt MUST survive pruning; expired rejected confirm & legacy receipts are pruned.
        self::assertSame(
            1,
            (int) DB::table('cmz_operation_receipts')
                ->where('scope', 'sales.confirm_offer.v1')
                ->where('key', $kPlaced)
                ->count(),
            'Successful sales.confirm_offer.v1 receipt must survive 31-day pruning.',
        );
        self::assertSame(
            0,
            (int) DB::table('cmz_operation_receipts')->where('key', $kRejected)->count(),
            'Expired rejected confirm receipt should be pruned after 31 days.',
        );
        self::assertSame(
            0,
            (int) DB::table('cmz_operation_receipts')->where('key', $kLegacy)->count(),
            'Expired legacy non-confirm receipt should be pruned after 31 days.',
        );

        // Replaying kPlaced after 31-day prune still returns exact immutable PlacementReceipt!
        $replayedAfterPrune = $this->confirmOffer($cartOk, $offerOk, $kPlaced, 'i1:s1', 'guest:prune-ok');
        self::assertTrue($replayedAfterPrune->isPlaced());
        self::assertTrue($replayedAfterPrune->replayed);
        self::assertSame($placed->orderId->value, $replayedAfterPrune->orderId?->value);
        self::assertSame($placed->eventId, $replayedAfterPrune->eventId);
        self::assertNotNull(Sales::confirmedCheckout()->acceptedForOrder($placed->orderId));

        // Confirm zero open corex_scope_tickets if table exists in database.
        $hasTickets = DB::selectOne("SELECT to_regclass('public.corex_scope_tickets') AS rel");
        if (is_object($hasTickets) && ($hasTickets->rel ?? null) !== null) {
            self::assertSame(0, (int) DB::table('corex_scope_tickets')->whereNull('closed_at')->count());
        }
    }

    private function createPickupCart(): CartView
    {
        $cart = Sales::carts()->create(new CreateCart($this->fixture->context()));
        $cart = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cart->id, $cart->version, $this->fixture->mugV1, 1));

        return Sales::conditionalCartChanges()->pickup(new ChangePickup(
            $cart->id,
            $cart->version,
            new PickupChoice(
                ShopFixture::LOCAL_PICKUP_METHOD,
                DeliveryMode::LocalPickup,
                ShopFixture::POINT_PROVIDER,
                ShopFixture::LOCAL_POINT_CODE,
            ),
        ));
    }

    /**
     * @return array{0: CartView, 1: OfferView}
     */
    private function prepareQuotedLocalPickupCart(string $scopeRef, string $subjectRef): array
    {
        $cart = $this->createPickupCart();
        $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id,
            expectedVersion: $cart->version,
            scopeRef: $scopeRef,
            subjectRef: $subjectRef,
            testMode: true,
        ));

        return [$cart, $offer];
    }

    private function confirmOffer(CartView $cart, OfferView $offer, string $key, string $scopeRef, string $subjectRef): PlacementReceipt
    {
        return Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            termsHash: $offer->termsHash,
            expectedTotal: $offer->total,
            idempotencyKey: IdempotencyKey::of($key),
            scopeRef: $scopeRef,
            subjectRef: $subjectRef,
            testMode: true,
        ));
    }

    private static function assertZeroSideEffects(ShopFixture $fixture): void
    {
        $state = ObservedPlacement::captureState($fixture);
        self::assertSame(0, $state['ordersCount']);
        self::assertSame(0, $state['cartPlacementsCount']);
        self::assertSame(0, $state['reservationsCount']);
        self::assertSame(0, $state['outboxOrderPlacedCount']);
        self::assertSame(1, $state['onHand']);
        self::assertSame(0, $state['reserved']);
        self::assertSame(1, $state['available']);
    }

    /**
     * @param  'shared'|'exclusive'  $holderMode
     * @param  callable(): mixed  $action
     * @return array{sawWaiter: bool, observedBeforeCommit: mixed, committedAtUs: int, actionFinishedAtUs: int, actionResult: mixed}
     */
    private function runTwoConnectionFence(string $holderMode, string $verifySql, callable $action, ?string $holderMutationSql = null): array
    {
        $config = DB::connection()->getConfig();
        $host = is_string($config['host'] ?? null) ? $config['host'] : '127.0.0.1';
        $port = (string) ($config['port'] ?? '5432');
        $database = is_string($config['database'] ?? null) ? $config['database'] : '';
        $username = is_string($config['username'] ?? null) ? $config['username'] : '';
        $password = is_string($config['password'] ?? null) ? $config['password'] : '';

        $script = <<<'PHP'
declare(strict_types=1);
$payload = json_decode((string) stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$pdo = new PDO($payload['dsn'], $payload['username'], $payload['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdo->beginTransaction();
$lockFn = $payload['holderMode'] === 'shared' ? 'pg_advisory_xact_lock_shared' : 'pg_advisory_xact_lock';
$expectedWaitMode = $payload['holderMode'] === 'shared' ? 'ExclusiveLock' : 'ShareLock';
$pdo->query("SELECT {$lockFn}(1129142785, 1)")->fetch();
if (is_string($payload['holderMutationSql']) && $payload['holderMutationSql'] !== '') {
    $pdo->exec($payload['holderMutationSql']);
}
fwrite(STDOUT, "READY\n");
fflush(STDOUT);

$deadline = microtime(true) + 4.0;
$sawWaiter = false;
while (microtime(true) < $deadline) {
    $stmt = $pdo->prepare(
        "SELECT count(*) FROM pg_locks
         WHERE locktype = 'advisory'
           AND classid = 1129142785
           AND objid = 1
           AND mode = ?
           AND NOT granted
           AND pid <> pg_backend_pid()"
    );
    $stmt->execute([$expectedWaitMode]);
    if ((int) $stmt->fetchColumn() > 0) {
        $sawWaiter = true;
        break;
    }
    usleep(10_000);
}

$observed = $pdo->query($payload['verifySql'])->fetchColumn();
$committedAtUs = (int) round(microtime(true) * 1_000_000);
$pdo->commit();

fwrite(STDOUT, json_encode([
    'sawWaiter' => $sawWaiter,
    'observedBeforeCommit' => $observed,
    'committedAtUs' => $committedAtUs,
], JSON_THROW_ON_ERROR) . "\n");
fflush(STDOUT);
PHP;

        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-r', $script], $spec, $pipes);
        if (! is_resource($proc)) {
            self::fail('Failed to start second PostgreSQL fence connection.');
        }

        fwrite($pipes[0], json_encode([
            'dsn' => "pgsql:host={$host};port={$port};dbname={$database}",
            'username' => $username,
            'password' => $password,
            'holderMode' => $holderMode,
            'verifySql' => $verifySql,
            'holderMutationSql' => $holderMutationSql,
        ], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);

        $ready = fgets($pipes[1]);
        if ($ready === false || trim($ready) !== 'READY') {
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            self::fail('Fence holder failed before READY: ' . $stderr);
        }

        $actionResult = $action();
        $actionFinishedAtUs = (int) round(microtime(true) * 1_000_000);

        $jsonLine = fgets($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        if ($exit !== 0 || ! is_string($jsonLine) || trim($jsonLine) === '') {
            self::fail("Fence holder exited with {$exit}: {$stderr}");
        }

        /** @var array{sawWaiter: bool, observedBeforeCommit: mixed, committedAtUs: int} $decoded */
        $decoded = json_decode(trim($jsonLine), true, 16, JSON_THROW_ON_ERROR);

        return [
            'sawWaiter' => $decoded['sawWaiter'],
            'observedBeforeCommit' => $decoded['observedBeforeCommit'],
            'committedAtUs' => $decoded['committedAtUs'],
            'actionFinishedAtUs' => $actionFinishedAtUs,
            'actionResult' => $actionResult,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function workerPayload(
        string $workerId,
        CartView $cart,
        OfferView $offer,
        string $key,
        string $scopeRef,
        string $subjectRef,
    ): array {
        return [
            'workerId' => $workerId,
            'cartId' => $cart->id->value,
            'offerId' => $offer->offerId,
            'cartVersion' => $cart->version,
            'termsHash' => $offer->termsHash,
            'totalMinor' => $offer->total->amountMinor,
            'currency' => ShopFixture::CURRENCY,
            'idempotencyKey' => $key,
            'scopeRef' => $scopeRef,
            'subjectRef' => $subjectRef,
            'testMode' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $w1
     * @param  array<string, mixed>  $w2
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runConfirmBarrierPair(array $w1, array $w2): array
    {
        $barrierDir = sys_get_temp_dir() . '/t14-barrier-' . bin2hex(random_bytes(6));
        mkdir($barrierDir, 0775, true);

        $w1['barrierDir'] = $barrierDir;
        $w2['barrierDir'] = $barrierDir;

        $p1 = null;
        $p2 = null;
        try {
            $p1 = $this->startConfirmWorker($w1);
            $p2 = $this->startConfirmWorker($w2);

            $deadline = hrtime(true) + 15_000_000_000;
            while (! is_file($barrierDir . '/ready.1') || ! is_file($barrierDir . '/ready.2')) {
                $p1->checkTimeout();
                $p2->checkTimeout();
                if (! $p1->isRunning() && ! is_file($barrierDir . '/ready.1')) {
                    throw new RuntimeException('Confirm worker 1 exited before barrier: ' . $p1->getErrorOutput() . $p1->getOutput());
                }
                if (! $p2->isRunning() && ! is_file($barrierDir . '/ready.2')) {
                    throw new RuntimeException('Confirm worker 2 exited before barrier: ' . $p2->getErrorOutput() . $p2->getOutput());
                }
                if (hrtime(true) > $deadline) {
                    throw new RuntimeException('Timeout waiting for confirm workers at barrier.');
                }
                usleep(1000);
            }

            file_put_contents($barrierDir . '/go', "go\n");

            $p1->wait();
            $p2->wait();

            if (! $p1->isSuccessful()) {
                throw new RuntimeException('Confirm worker 1 failed: ' . $p1->getErrorOutput() . $p1->getOutput());
            }
            if (! $p2->isSuccessful()) {
                throw new RuntimeException('Confirm worker 2 failed: ' . $p2->getErrorOutput() . $p2->getOutput());
            }

            return [
                json_decode(trim($p1->getOutput()), true, flags: JSON_THROW_ON_ERROR),
                json_decode(trim($p2->getOutput()), true, flags: JSON_THROW_ON_ERROR),
            ];
        } finally {
            foreach ([$p1, $p2] as $proc) {
                if ($proc instanceof Process && $proc->isRunning()) {
                    $proc->stop(1);
                }
            }
            foreach (glob($barrierDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($barrierDir);
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function startConfirmWorker(array $spec): Process
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/confirm_worker.php'], getcwd() ?: null);
        $process->setInput(json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process->setTimeout(30);
        $process->start();

        return $process;
    }

    /**
     * @param  array<string, mixed>  $r1
     * @param  array<string, mixed>  $r2
     */
    private static function overlapMs(array $r1, array $r2): float
    {
        $overlapNs = max(0, min((int) $r1['finishedAtNs'], (int) $r2['finishedAtNs']) - max((int) $r1['startedAtNs'], (int) $r2['startedAtNs']));

        return round($overlapNs / 1_000_000, 3);
    }
}
