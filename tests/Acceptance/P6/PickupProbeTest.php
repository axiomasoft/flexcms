<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Errors\IdempotencyConflict;
use Commerz\Identity\IdempotencyKey;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Contracts\PickupPointProvider;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Quotes\Enums\AdjustmentTarget;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\RemoveCartLine;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\CartAlreadyPlaced;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Sales\Orders\Enums\FulfillmentState;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Sales\Orders\Enums\PaymentState;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\DisableMethod;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Illuminate\Foundation\Application;
use Packman\Plugins\Contracts\Contributions\Contributions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

require_once __DIR__ . '/ShopFixture.php';
require_once __DIR__ . '/ObservedPlacement.php';

/**
 * Acceptance probe P6 (T04) against pinned Commerz release (commit d76f5652994f764594650f2ab199a5a8b722a7c8).
 *
 * Tests asserting J6 pickup/confirmation semantics fail reproducibly on the unmodified pinned release
 * and record structured observations for T14, while the Shipping baseline tests pass to localize the boundary.
 */
final class PickupProbeTest extends TestCase
{
    private static Application $sharedApp;
    private Application $app;
    private ShopFixture $fixture;
    private ObservedPlacement $observer;

    public static function setUpBeforeClass(): void
    {
        self::$sharedApp = ShopFixture::bootApplication();
    }

    protected function setUp(): void
    {
        $this->app = self::$sharedApp;
        ShopFixture::resetDatabase();
        $this->fixture = ShopFixture::build();
        $this->observer = new ObservedPlacement;
        ObservedPlacement::recordEnvironment($this->app);
    }

    /**
     * @return iterable<string, array{DeliveryMode}>
     */
    public static function pickupModes(): iterable
    {
        yield 'LocalPickup' => [DeliveryMode::LocalPickup];
        yield 'PickupPoint' => [DeliveryMode::PickupPoint];
    }

    #[DataProvider('pickupModes')]
    public function test_physical_pickup_places_order_without_buyer_shipping_address(DeliveryMode $mode): void
    {
        $caseId = 'PhysicalPickup:' . $mode->value;
        $before = ObservedPlacement::captureState($this->fixture);

        $cart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $chosen = $mode === DeliveryMode::LocalPickup
            ? $this->fixture->selectLocalPickup($cart->id)
            : $this->fixture->selectPickupPoint($cart->id);

        $expectedCode = $mode === DeliveryMode::LocalPickup
            ? ShopFixture::LOCAL_POINT_CODE
            : ShopFixture::PUDO_POINT_CODE;

        self::assertSame($expectedCode, $chosen->pickupPoint?->pointId);
        self::assertSame(ShopFixture::POINT_PROVIDER, $chosen->pickupPoint?->provider);
        self::assertSame($mode, $chosen->pickupPoint?->mode);
        self::assertNull($chosen->shippingAddress);
        self::assertNull($chosen->billingAddress);

        $quote = Sales::carts()->quote($chosen->id);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $quote->total->amountMinor);
        self::assertCount(2, $quote->taxLines);
        self::assertSame(AdjustmentTarget::Line, $quote->taxLines[0]->target);
        self::assertSame(AdjustmentTarget::Delivery, $quote->taxLines[1]->target);
        self::assertSame('demo', $quote->taxLines[0]->code);
        self::assertSame(0, $quote->taxLines[0]->rate->basisPoints);

        $exception = null;
        $order = null;
        try {
            $order = Sales::checkout()->place(new PlaceOrder(
                $chosen->id,
                $quote->total,
                IdempotencyKey::of('p6-pickup-' . $mode->value),
            ));
        } catch (Throwable $e) {
            $exception = $e;
        }

        $afterCart = Sales::carts()->find($chosen->id);
        $after = ObservedPlacement::captureState($this->fixture, $afterCart);

        ObservedPlacement::appendCase($this->app, [
            'caseId' => $caseId,
            'stage' => $exception !== null ? 'place' : 'completed',
            'owner' => 'commerz-sales (OrderPlacement::prepare) + commerz (DeliverySelection)',
            'selectedPoint' => [
                'provider' => $chosen->pickupPoint?->provider,
                'code' => $chosen->pickupPoint?->pointId,
                'mode' => $chosen->pickupPoint?->mode->value,
                'addressLines' => $chosen->pickupPoint?->address->lines,
            ],
            'pricingAddressLines' => $chosen->pickupPoint?->address->lines,
            'buyerShippingAddress' => null,
            'quoteTotalMinor' => $quote->total->amountMinor,
            'deliveryCharge' => ObservedPlacement::describeDeliveryCharge($quote->delivery),
            'before' => $before,
            'after' => $after,
            'order' => $order !== null ? $this->observer->describeOrder($order) : null,
            'exceptionClass' => $exception !== null ? $exception::class : null,
            'exceptionMessage' => $exception?->getMessage(),
        ]);

        if ($exception instanceof ShippingAddressRequired) {
            self::assertSame(0, $after['ordersCount']);
            self::assertSame(1, $after['onHand']);
            self::assertSame(0, $after['reserved']);
            self::assertSame(1, $after['available']);

            self::fail(sprintf(
                '[%s] P6 diagnostic red (Commerz d76f5652): Checkout::place() threw %s ("%s") for %s with null buyer shippingAddress; orders=%d.',
                $caseId,
                $exception::class,
                $exception->getMessage(),
                $mode->value,
                $after['ordersCount'],
            ));
        }

        if ($exception !== null) {
            throw $exception;
        }

        self::assertNotNull($order);
        self::assertSame(OrderState::Placed, $order->state);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $order->total->amountMinor);
    }

    public function test_closed_pickup_point_is_rejected_and_control_records_point_leak(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);

        Shipping::pickupPoints()->disable(ShopFixture::POINT_PROVIDER, ShopFixture::LOCAL_POINT_CODE);

        // Probe 1 (N11): null buyer address, closed LocalPickup point -> quote must reject closed point.
        $cartNoAddr = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $chosenNoAddr = $this->fixture->selectLocalPickup($cartNoAddr->id);

        $quoteException = null;
        $quoteTotal = null;
        $quoteDelivery = null;
        try {
            $quote = Sales::carts()->quote($chosenNoAddr->id);
            $quoteTotal = $quote->total->amountMinor;
            $quoteDelivery = ObservedPlacement::describeDeliveryCharge($quote->delivery);
        } catch (Throwable $e) {
            $quoteException = $e;
        }

        // Control X: attach synthetic shippingAddress to observe which point/delivery snapshot enters cmz_orders.
        $cartCtrl = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $this->fixture->selectLocalPickup($cartCtrl->id);
        Sales::carts()->setAddress(new SetCartAddress($cartCtrl->id, AddressRole::Shipping, ShopFixture::syntheticBuyerAddress()));
        $ctrlQuote = Sales::carts()->quote($cartCtrl->id);

        $ctrlOrder = null;
        $ctrlException = null;
        try {
            $ctrlOrder = Sales::checkout()->place(new PlaceOrder(
                $cartCtrl->id,
                $ctrlQuote->total,
                IdempotencyKey::of('p6-closed-point-control'),
            ));
        } catch (Throwable $e) {
            $ctrlException = $e;
        }

        $afterCtrlCart = Sales::carts()->find($cartCtrl->id);
        $after = ObservedPlacement::captureState($this->fixture, $afterCtrlCart);

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'ClosedPointControl',
            'stage' => $quoteException === null ? 'quote' : 'place',
            'owner' => 'commerz (DeliverySelection) + commerz-sales (CartQuoter, OrderWriter) + commerz-shipping (DeliveryStage, MethodPricer)',
            'selectedPoint' => [
                'provider' => ShopFixture::POINT_PROVIDER,
                'code' => ShopFixture::LOCAL_POINT_CODE,
                'status' => 'disabled',
            ],
            'quoteWithoutAddressSucceeded' => $quoteException === null,
            'quoteTotalMinor' => $quoteTotal,
            'quoteDeliveryCharge' => $quoteDelivery,
            'quoteExceptionClass' => $quoteException !== null ? $quoteException::class : null,
            'controlWithAddressOrderPlaced' => $ctrlOrder !== null,
            'controlCartPickupPoint' => $afterCtrlCart->pickupPoint?->pointId,
            'controlOrder' => $ctrlOrder !== null ? $this->observer->describeOrder($ctrlOrder) : null,
            'controlExceptionClass' => $ctrlException !== null ? $ctrlException::class : null,
            'before' => $before,
            'after' => $after,
        ]);

        if ($quoteException === null) {
            self::fail(sprintf(
                '[ClosedPointControl] P6 diagnostic red (Commerz d76f5652): Carts::quote() priced disabled point %s/%s at %d minor RUB; control with synthetic address placed order=%s with delivery=%s and cart.pickupPoint=%s (no pickup point snapshot in DeliveryCharge).',
                ShopFixture::POINT_PROVIDER,
                ShopFixture::LOCAL_POINT_CODE,
                (int) $quoteTotal,
                $ctrlOrder !== null ? $this->observer->maskUuid('order', $ctrlOrder->id->value) : 'none',
                json_encode($ctrlOrder !== null ? ObservedPlacement::describeDeliveryCharge($ctrlOrder->delivery) : null, JSON_UNESCAPED_SLASHES),
                $afterCtrlCart->pickupPoint?->pointId ?? 'null',
            ));
        }

        self::assertNull($ctrlOrder, 'Disabled pickup point must not produce an order even with synthetic address.');
    }

    public function test_twin_point_disabled_provider_is_rejected_without_fallback(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);

        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            'alpha',
            'p1',
            \Commerz\Measures\LocalizedText::of('ru', 'Alpha P1'),
            ShopFixture::pointAddress('Проезд Альфа, 1'),
            DeliveryMode::LocalPickup,
        ));
        Shipping::pickupPoints()->disable('alpha', 'p1');

        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            'beta',
            'p1',
            \Commerz\Measures\LocalizedText::of('ru', 'Beta P1'),
            ShopFixture::pointAddress('Проезд Бета, 9'),
            DeliveryMode::LocalPickup,
        ));

        $cart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $this->fixture->selectLocalPickup($cart->id, 'alpha', 'p1', 'Проезд Альфа, 1');

        $quoteException = null;
        $quoteTotal = null;
        try {
            $quote = Sales::carts()->quote($cart->id);
            $quoteTotal = $quote->total->amountMinor;
        } catch (Throwable $e) {
            $quoteException = $e;
        }

        /** @var PickupPointProvider $dbProvider */
        $dbProvider = $this->app->make(Contributions::class)->get(
            PickupPointProvider::KIND,
            'database',
            PickupPointProvider::class,
        );
        $fallbackPoint = $dbProvider->find('p1', $this->fixture->context());

        $after = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'TwinPoint',
            'stage' => 'quote',
            'owner' => 'commerz (DeliverySelection) + commerz-shipping (DeliveryStage, DatabasePickupPointProvider)',
            'selectedPoint' => ['provider' => 'alpha', 'code' => 'p1', 'status' => 'disabled'],
            'activeTwinPoint' => ['provider' => 'beta', 'code' => 'p1', 'status' => 'active'],
            'quoteTotalMinor' => $quoteTotal,
            'quoteExceptionClass' => $quoteException !== null ? $quoteException::class : null,
            'databaseProviderFindReturnedProvider' => $fallbackPoint?->provider,
            'before' => $before,
            'after' => $after,
        ]);

        if ($quoteException === null) {
            self::fail(sprintf(
                '[TwinPoint] P6 diagnostic red (Commerz d76f5652): Carts::quote() priced disabled alpha/p1 at %d minor RUB because DeliverySelection drops pickupPoint; DatabasePickupPointProvider::find("p1") fell back to active provider "%s".',
                (int) $quoteTotal,
                $fallbackPoint?->provider ?? 'null',
            ));
        }
    }

    public function test_equal_total_variant_swap_requires_reconfirmation(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);

        $cart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $this->fixture->selectCourierWithSyntheticAddress($cart->id);
        $quote = Sales::carts()->quote($cart->id);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $quote->total->amountMinor);

        // Swap v1 -> v2 at identical 1299.00 RUB between quote and place.
        $lineId = Sales::carts()->find($cart->id)->lines[0]->id;
        Sales::carts()->removeLine(new RemoveCartLine($cart->id, $lineId));
        Sales::carts()->addLine(new AddCartLine($cart->id, $this->fixture->mugV2, 1));

        $order = null;
        $exception = null;
        try {
            $order = Sales::checkout()->place(new PlaceOrder(
                $cart->id,
                $quote->total,
                IdempotencyKey::of('p6-equal-total'),
            ));
        } catch (Throwable $e) {
            $exception = $e;
        }

        $after = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));

        $v2Level = Inventory::stock()->level($this->fixture->mugV2Item, $this->fixture->locationId);

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'EqualTotal',
            'stage' => 'place',
            'owner' => 'commerz-sales (OrderPlacement::prepare lacks termsHash/cartVersion check; ConfirmedCheckout missing)',
            'quotedSellable' => $this->observer->maskUuid('v1', (string) $this->fixture->mugV1),
            'placedSellable' => $order !== null ? $this->observer->maskUuid('v2', (string) $order->lines[0]->sellable) : null,
            'quoteTotalMinor' => $quote->total->amountMinor,
            'placedV2Stock' => ['onHand' => $v2Level->onHand, 'reserved' => $v2Level->reserved, 'available' => $v2Level->available],
            'order' => $order !== null ? $this->observer->describeOrder($order) : null,
            'exceptionClass' => $exception !== null ? $exception::class : null,
            'before' => $before,
            'after' => $after,
        ]);

        if ($order !== null) {
            self::fail(sprintf(
                '[EqualTotal] P6 diagnostic red (Commerz d76f5652): Checkout::place() accepted variant swap (quoted=%s, placed=%s) because expectedTotal (%d) stayed equal and no termsHash/cartVersion guard exists.',
                $this->observer->maskUuid('v1', (string) $this->fixture->mugV1),
                $this->observer->maskUuid('v2', (string) $order->lines[0]->sellable),
                $order->total->amountMinor,
            ));
        }
    }

    public function test_shipping_baseline_reserves_stock_and_replays_after_method_disable(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);
        self::assertSame(1, $before['onHand']);
        self::assertSame(0, $before['reserved']);
        self::assertSame(1, $before['available']);

        $cart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $this->fixture->selectCourierWithSyntheticAddress($cart->id);
        $quote = Sales::carts()->quote($cart->id);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $quote->total->amountMinor);

        $key = IdempotencyKey::of('p6-shipping-baseline');
        $order = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, $key));

        self::assertSame(OrderState::Placed, $order->state);
        self::assertSame(PaymentState::Unpaid, $order->paymentState);
        self::assertSame(FulfillmentState::Unfulfilled, $order->fulfillmentState);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $order->total->amountMinor);

        $afterPlaceCart = Sales::carts()->find($cart->id);
        $afterPlace = ObservedPlacement::captureState($this->fixture, $afterPlaceCart);
        self::assertSame(CartState::Converted, $afterPlaceCart->state);
        self::assertSame(1, $afterPlace['onHand']);
        self::assertSame(1, $afterPlace['reserved']);
        self::assertSame(0, $afterPlace['available']);
        self::assertSame(1, $afterPlace['ordersCount']);
        self::assertSame(1, $afterPlace['cartPlacementsCount']);
        self::assertSame(1, $afterPlace['reservationsCount']);
        self::assertSame(1, $afterPlace['outboxOrderPlacedCount']);

        // Lost reply + disable shipping method -> replay with same key must return identical order without re-checking availability.
        Shipping::methods()->disable(new DisableMethod($this->fixture->courierMethodId));
        $replayed = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, $key));
        self::assertTrue($replayed->id->equals($order->id));

        $afterReplay = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        self::assertSame($afterPlace, $afterReplay);

        // New key on converted cart -> CartAlreadyPlaced.
        $alreadyPlacedThrown = false;
        try {
            Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, IdempotencyKey::of('p6-shipping-second-key')));
        } catch (CartAlreadyPlaced) {
            $alreadyPlacedThrown = true;
        }
        self::assertTrue($alreadyPlacedThrown);

        // Same key with different expectedTotal -> IdempotencyConflict.
        $conflictThrown = false;
        try {
            Sales::checkout()->place(new PlaceOrder($cart->id, Money::ofMinor(129899, ShopFixture::CURRENCY), $key));
        } catch (IdempotencyConflict) {
            $conflictThrown = true;
        }
        self::assertTrue($conflictThrown);

        // Cancel order -> stock returns to 1/0/1; replay of K1 returns same order (now cancelled).
        $cancelled = Sales::orders()->cancel(new CancelOrder($order->id, CancelReason::Customer));
        self::assertSame(OrderState::Cancelled, $cancelled->state);
        $afterCancel = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        self::assertSame(1, $afterCancel['onHand']);
        self::assertSame(0, $afterCancel['reserved']);
        self::assertSame(1, $afterCancel['available']);

        $replayedAfterCancel = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, $key));
        self::assertTrue($replayedAfterCancel->id->equals($order->id));
        self::assertSame(OrderState::Cancelled, $replayedAfterCancel->state);

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'ShippingBaselineAndLostReply',
            'stage' => 'completed',
            'owner' => 'baseline_pass',
            'before' => $before,
            'afterPlace' => $afterPlace,
            'afterReplay' => $afterReplay,
            'afterCancel' => $afterCancel,
            'order' => $this->observer->describeOrder($order),
        ]);
    }

    public function test_courier_without_shipping_address_is_rejected(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);

        $cart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        Sales::carts()->selectDelivery(new SelectDelivery(
            $cart->id,
            ShopFixture::COURIER_METHOD,
            DeliveryMode::Shipping,
        ));

        $exception = null;
        try {
            Sales::carts()->quote($cart->id);
        } catch (ShippingAddressRequired $e) {
            $exception = $e;
        }

        $after = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        self::assertInstanceOf(ShippingAddressRequired::class, $exception);
        self::assertSame(0, $after['ordersCount']);

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'CourierWithoutAddress',
            'stage' => 'quote',
            'owner' => 'baseline_pass',
            'before' => $before,
            'after' => $after,
            'exceptionClass' => $exception::class,
        ]);
    }
}
