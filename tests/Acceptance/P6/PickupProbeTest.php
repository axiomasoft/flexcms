<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Errors\CommerzException;
use Commerz\Errors\IdempotencyConflict;
use Commerz\Identity\IdempotencyKey;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Contracts\PickupPointProvider;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Quotes\Enums\AdjustmentTarget;
use Commerz\Quotes\Exceptions\QuoteFailed;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\RemoveCartLine;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\CartAlreadyPlaced;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Checkout\Exceptions\QuoteChanged;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Sales\Orders\Enums\FulfillmentState;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Sales\Orders\Enums\PaymentState;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\DisableMethod;
use Commerz\Shipping\Options\Exceptions\DeliveryUnavailable;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Packman\Plugins\Contracts\Contributions\Contributions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/ShopFixture.php';
require_once __DIR__ . '/ObservedPlacement.php';

/**
 * Acceptance probe P6 (T04) against pinned Commerz release (commit d76f5652994f764594650f2ab199a5a8b722a7c8).
 *
 * Tests asserting J6 pickup/confirmation semantics fail reproducibly on the unmodified pinned release
 * and record structured observations for T14, while DB safety guard, Shipping baseline, and Courier
 * negative probes pass to localize boundaries. Diagnostic red P6 does not close J6.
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

    public function test_reset_database_refuses_non_disposable_db_and_preserves_unrelated_tables(): void
    {
        $storesBefore = (int) DB::table('cmz_stores')->count();
        self::assertSame(1, $storesBefore);

        $wrongDbRejected = false;
        try {
            ShopFixture::assertDisposableDatabase('non_disposable_prod_db');
        } catch (RuntimeException) {
            $wrongDbRejected = true;
        }
        self::assertTrue($wrongDbRejected, 'Mismatching P6_DISPOSABLE_DB must be rejected before any write.');
        self::assertSame(1, (int) DB::table('cmz_stores')->count());

        $missingMarkerRejected = false;
        try {
            ShopFixture::assertDisposableDatabase(requiredMarker: 'missing-disposable-marker');
        } catch (RuntimeException) {
            $missingMarkerRejected = true;
        }
        self::assertTrue($missingMarkerRejected, 'Missing disposable-stand marker must be rejected before any write.');
        self::assertSame(1, (int) DB::table('cmz_stores')->count());

        $unrelatedSurvived = false;
        $externalFkBlocked = false;
        $preExistingCollisionPreserved = false;

        $suffix = bin2hex(random_bytes(4));
        $unrelatedParent = 'cmz_unrelated_fixture_' . $suffix;
        $unrelatedChild = 'p6_unrelated_child_' . $suffix;
        $externalFkTable = 'p6_external_fk_guard_' . $suffix;
        $preExistingTable = 'cmz_preexisting_guard_' . $suffix;

        /** @var list<string> $ownedTables */
        $ownedTables = [];
        $createOwnedTable = static function (string $table, string $ddl) use (&$ownedTables): void {
            DB::statement($ddl);
            $ownedTables[] = $table;
        };

        // Negative control: if a table with a colliding name already exists, creation without IF NOT EXISTS must fail
        // and cleanup must only drop tables actually created by this probe.
        DB::statement("CREATE TABLE \"{$preExistingTable}\" (id integer PRIMARY KEY, label text NOT NULL)");
        try {
            DB::table($preExistingTable)->insert(['id' => 1, 'label' => 'pre-existing']);
            $collisionRejected = false;
            try {
                $createOwnedTable($preExistingTable, "CREATE TABLE \"{$preExistingTable}\" (id integer PRIMARY KEY, label text NOT NULL)");
            } catch (QueryException) {
                $collisionRejected = true;
            }
            self::assertTrue($collisionRejected, 'Probe must fail cleanly without IF NOT EXISTS when a colliding table already exists.');
            self::assertNotContains($preExistingTable, $ownedTables);

            $createOwnedTable($unrelatedParent, "CREATE TABLE \"{$unrelatedParent}\" (id integer PRIMARY KEY, label text NOT NULL)");
            $createOwnedTable($unrelatedChild, "CREATE TABLE \"{$unrelatedChild}\" (id integer PRIMARY KEY, fixture_id integer NOT NULL REFERENCES \"{$unrelatedParent}\"(id))");

            DB::table($unrelatedParent)->insert(['id' => 1, 'label' => 'keep-me']);
            DB::table($unrelatedChild)->insert(['id' => 1, 'fixture_id' => 1]);

            ShopFixture::resetDatabase();

            self::assertSame(0, (int) DB::table('cmz_stores')->count(), 'Allowlisted Commerz tables must be truncated.');
            self::assertSame(1, (int) DB::table($unrelatedParent)->count(), 'Unrelated cmz_* table outside allowlist must remain untouched.');
            self::assertSame(1, (int) DB::table($unrelatedChild)->count(), 'Dependent non-cmz table must remain untouched.');
            self::assertSame('pre-existing', DB::table($preExistingTable)->where('id', 1)->value('label'), 'Pre-existing colliding table row must remain untouched.');
            $unrelatedSurvived = true;

            $this->fixture = ShopFixture::build();
            self::assertSame(1, (int) DB::table('cmz_stores')->count());

            $createOwnedTable($externalFkTable, "CREATE TABLE \"{$externalFkTable}\" (id integer PRIMARY KEY, store_id uuid NOT NULL REFERENCES cmz_stores(id))");
            try {
                ShopFixture::resetDatabase();
            } catch (QueryException $e) {
                $externalFkBlocked = str_contains(strtolower($e->getMessage()), 'foreign key')
                    || str_contains((string) $e->getCode(), '0A000');
            }
            self::assertTrue($externalFkBlocked, 'TRUNCATE without CASCADE must refuse when an external table holds a FK to a Commerz table.');
            self::assertSame(1, (int) DB::table('cmz_stores')->count(), 'Failed reset must preserve existing Commerz rows.');
        } finally {
            foreach (array_reverse($ownedTables) as $ownedTable) {
                DB::statement("DROP TABLE IF EXISTS \"{$ownedTable}\"");
            }
            // Verify the pre-existing table survived owned-table cleanup before removing our fixture table.
            $preExistingRow = DB::table($preExistingTable)->where('id', 1)->first();
            $preExistingCollisionPreserved = $preExistingRow !== null && ($preExistingRow->label ?? null) === 'pre-existing';
            DB::statement("DROP TABLE IF EXISTS \"{$preExistingTable}\"");
            ShopFixture::resetDatabase();
            $this->fixture = ShopFixture::build();
        }
        self::assertTrue($preExistingCollisionPreserved, 'Pre-existing colliding table must remain intact after probe cleanup.');

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'DisposableDbGuard',
            'stage' => 'guard',
            'owner' => 'flexcms (P6 ShopFixture)',
            'wrongDbRejected' => $wrongDbRejected,
            'missingMarkerRejected' => $missingMarkerRejected,
            'unrelatedTablesPreserved' => $unrelatedSurvived,
            'preExistingCollisionPreserved' => $preExistingCollisionPreserved,
            'externalFkCascadeBlocked' => $externalFkBlocked,
        ]);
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
        $expectedStreet = $mode === DeliveryMode::LocalPickup
            ? 'Проезд Макетов, 1'
            : 'Проезд Макетов, 2';

        self::assertSame($expectedCode, $chosen->pickupPoint?->pointId);
        self::assertSame(ShopFixture::POINT_PROVIDER, $chosen->pickupPoint?->provider);
        self::assertSame($mode, $chosen->pickupPoint?->mode);
        self::assertNull($chosen->shippingAddress);
        self::assertNull($chosen->billingAddress);

        $afterSelectDelivery = ObservedPlacement::captureState($this->fixture, $chosen);

        $quote = Sales::carts()->quote($chosen->id);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $quote->total->amountMinor);
        self::assertCount(2, $quote->taxLines);
        self::assertSame(AdjustmentTarget::Line, $quote->taxLines[0]->target);
        self::assertSame(AdjustmentTarget::Delivery, $quote->taxLines[1]->target);
        self::assertSame('demo', $quote->taxLines[0]->code);
        self::assertSame(0, $quote->taxLines[0]->rate->basisPoints);

        $beforePlace = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($chosen->id));

        $exception = null;
        $order = null;
        try {
            $order = Sales::checkout()->place(new PlaceOrder(
                $chosen->id,
                $quote->total,
                IdempotencyKey::of('p6-pickup-' . $mode->value),
            ));
        } catch (ShippingAddressRequired $e) {
            $exception = $e;
        }

        $fetchedOrder = $order !== null ? Sales::orders()->find($order->id) : null;
        $afterCart = Sales::carts()->find($chosen->id);
        $after = ObservedPlacement::captureState($this->fixture, $afterCart);
        $describedException = ObservedPlacement::describeException($exception);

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
            'inferredPricingAddressSource' => 'CartRow::pickupPoint->toDeliveryAddress() (derived from CartQuoter, not returned by DeliveryCharge)',
            'buyerShippingAddress' => null,
            'quoteTotalMinor' => $quote->total->amountMinor,
            'deliveryCharge' => ObservedPlacement::describeDeliveryCharge($quote->delivery),
            'before' => $before,
            'afterSelectDelivery' => $afterSelectDelivery,
            'beforePlace' => $beforePlace,
            'after' => $after,
            'order' => $fetchedOrder !== null ? $this->observer->describeOrder($fetchedOrder) : null,
            'exceptionClass' => $describedException['class'] ?? null,
            'exceptionCode' => $describedException['code'] ?? null,
            'exceptionMessage' => $describedException['message'] ?? null,
        ]);

        if ($exception !== null) {
            self::assertSame('sales.shipping_address_required', $exception->code());
            self::assertSame(0, $after['ordersCount']);
            self::assertSame(0, $after['cartPlacementsCount']);
            self::assertSame(0, $after['reservationsCount']);
            self::assertSame(0, $after['outboxOrderPlacedCount']);
            self::assertSame(1, $after['onHand']);
            self::assertSame(0, $after['reserved']);
            self::assertSame(1, $after['available']);
            self::assertSame(CartState::Open->value, $after['cartState']);

            self::fail(sprintf(
                '[%s] P6 diagnostic red (Commerz d76f5652, NOT J6 pass): Checkout::place() threw %s [%s] ("%s") for %s with null buyer shippingAddress; orders=%d.',
                $caseId,
                $exception::class,
                $exception->code(),
                $exception->getMessage(),
                $mode->value,
                $after['ordersCount'],
            ));
        }

        self::assertNotNull($fetchedOrder);
        self::assertSame(OrderState::Placed, $fetchedOrder->state);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $fetchedOrder->total->amountMinor);
        $describedOrder = $this->observer->describeOrder($fetchedOrder);
        self::assertTrue(
            $describedOrder['hasPickupPointSnapshot'],
            sprintf('[%s] Placed order must persist complete pickup point snapshot in Orders::find.', $caseId),
        );
        self::assertNotNull($chosen->pickupPoint);
        self::assertSame(
            ObservedPlacement::normalizePointDestination($chosen->pickupPoint),
            $describedOrder['normalizedPickupPointSnapshot'],
            sprintf('[%s] Placed order pickup point snapshot must match selected provider, code, mode, and address.', $caseId),
        );
    }

    #[DataProvider('pickupModes')]
    public function test_closed_pickup_point_is_rejected_and_control_records_point_leak(DeliveryMode $mode): void
    {
        $caseId = 'ClosedPointControl:' . $mode->value;
        $pointCode = $mode === DeliveryMode::LocalPickup
            ? ShopFixture::LOCAL_POINT_CODE
            : ShopFixture::PUDO_POINT_CODE;

        $before = ObservedPlacement::captureState($this->fixture);

        Shipping::pickupPoints()->disable(ShopFixture::POINT_PROVIDER, $pointCode);

        // Probe 1 (N11 row 1): null buyer address, closed point -> quote must reject closed point with domain error.
        $cartNoAddr = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $chosenNoAddr = $mode === DeliveryMode::LocalPickup
            ? $this->fixture->selectLocalPickup($cartNoAddr->id)
            : $this->fixture->selectPickupPoint($cartNoAddr->id);

        $afterSelectDelivery = ObservedPlacement::captureState($this->fixture, $chosenNoAddr);
        $beforePlace = $afterSelectDelivery;

        $quoteException = null;
        $quoteTotal = null;
        $quoteDelivery = null;
        try {
            $quote = Sales::carts()->quote($chosenNoAddr->id);
            $quoteTotal = $quote->total->amountMinor;
            $quoteDelivery = ObservedPlacement::describeDeliveryCharge($quote->delivery);
        } catch (QuoteFailed|DeliveryUnavailable $e) {
            self::assertExpectedPointRejection($e);
            $quoteException = $e;
        }

        $afterProbe1 = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($chosenNoAddr->id));
        if ($quoteException !== null) {
            self::assertSame(0, $afterProbe1['ordersCount']);
            self::assertSame(0, $afterProbe1['cartPlacementsCount']);
            self::assertSame(0, $afterProbe1['reservationsCount']);
            self::assertSame(0, $afterProbe1['outboxOrderPlacedCount']);
            self::assertSame(1, $afterProbe1['onHand']);
            self::assertSame(0, $afterProbe1['reserved']);
            self::assertSame(1, $afterProbe1['available']);
        }

        // Control X (diagnostic only): attach synthetic shippingAddress to observe what enters cmz_orders via Orders::find.
        $cartCtrl = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        if ($mode === DeliveryMode::LocalPickup) {
            $this->fixture->selectLocalPickup($cartCtrl->id);
        } else {
            $this->fixture->selectPickupPoint($cartCtrl->id);
        }
        Sales::carts()->setAddress(new SetCartAddress($cartCtrl->id, AddressRole::Shipping, ShopFixture::syntheticBuyerAddress()));
        $ctrlBeforeQuote = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cartCtrl->id));

        $ctrlOrder = null;
        $ctrlFetchedOrder = null;
        $ctrlException = null;
        try {
            $ctrlQuote = Sales::carts()->quote($cartCtrl->id);
            $ctrlOrder = Sales::checkout()->place(new PlaceOrder(
                $cartCtrl->id,
                $ctrlQuote->total,
                IdempotencyKey::of('p6-closed-point-control-' . $mode->value),
            ));
            $ctrlFetchedOrder = Sales::orders()->find($ctrlOrder->id);
        } catch (QuoteFailed|DeliveryUnavailable $e) {
            self::assertExpectedPointRejection($e);
            $ctrlException = $e;
        }

        $afterCtrlCart = Sales::carts()->find($cartCtrl->id);
        $after = ObservedPlacement::captureState($this->fixture, $afterCtrlCart);
        $describedQuoteEx = ObservedPlacement::describeException($quoteException);
        $describedCtrlEx = ObservedPlacement::describeException($ctrlException);
        $describedCtrlOrder = $ctrlFetchedOrder !== null ? $this->observer->describeOrder($ctrlFetchedOrder) : null;

        ObservedPlacement::appendCase($this->app, [
            'caseId' => $caseId,
            'diagnosticRole' => 'n11_closed_point_and_synthetic_address_control',
            'stage' => $quoteException === null ? 'quote' : 'place',
            'owner' => 'commerz (DeliverySelection) + commerz-sales (CartQuoter, OrderWriter) + commerz-shipping (DeliveryStage, MethodPricer)',
            'selectedPoint' => [
                'provider' => ShopFixture::POINT_PROVIDER,
                'code' => $pointCode,
                'mode' => $mode->value,
                'status' => 'disabled',
            ],
            'quoteWithoutAddressSucceeded' => $quoteException === null,
            'quoteTotalMinor' => $quoteTotal,
            'quoteDeliveryCharge' => $quoteDelivery,
            'quoteExceptionClass' => $describedQuoteEx['class'] ?? null,
            'quoteExceptionCode' => $describedQuoteEx['code'] ?? null,
            'quoteExceptionPreviousClass' => $describedQuoteEx['previousClass'] ?? null,
            'quoteExceptionPreviousCode' => $describedQuoteEx['previousCode'] ?? null,
            'controlWithAddressOrderPlaced' => $ctrlFetchedOrder !== null,
            'controlBeforePlace' => $ctrlBeforeQuote,
            'controlCartPickupPoint' => $afterCtrlCart->pickupPoint?->pointId,
            'controlOrder' => $describedCtrlOrder,
            'controlExceptionClass' => $describedCtrlEx['class'] ?? null,
            'controlExceptionCode' => $describedCtrlEx['code'] ?? null,
            'before' => $before,
            'afterSelectDelivery' => $afterSelectDelivery,
            'beforePlace' => $beforePlace,
            'after' => $after,
        ]);

        if ($quoteException === null) {
            self::fail(sprintf(
                '[%s] P6 diagnostic red (Commerz d76f5652, NOT J6 pass): Carts::quote() priced disabled point %s/%s (%s) at %d minor RUB; synthetic-address control placed order=%s via Orders::find with hasPickupPointSnapshot=%s, shippingAddress=%s, delivery=%s, and cart.pickupPoint=%s.',
                $caseId,
                ShopFixture::POINT_PROVIDER,
                $pointCode,
                $mode->value,
                (int) $quoteTotal,
                $ctrlFetchedOrder !== null ? $this->observer->maskUuid('order', $ctrlFetchedOrder->id->value) : 'none',
                ($describedCtrlOrder['hasPickupPointSnapshot'] ?? false) ? 'true' : 'false',
                json_encode($describedCtrlOrder['shippingAddress'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($describedCtrlOrder['delivery'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $afterCtrlCart->pickupPoint?->pointId ?? 'null',
            ));
        }

        self::assertNull($ctrlFetchedOrder, 'Disabled pickup point must not produce an order even with synthetic address.');
        self::assertSame(0, $after['ordersCount']);
        self::assertSame(0, $after['reservationsCount']);
        self::assertSame(0, $after['outboxOrderPlacedCount']);
    }

    public function test_twin_point_disabled_provider_is_rejected_without_fallback(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);

        // Disable local/p1 so only beta/p1 is active while alpha/p1 is disabled.
        Shipping::pickupPoints()->disable(ShopFixture::POINT_PROVIDER, ShopFixture::LOCAL_POINT_CODE);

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
        $chosen = $this->fixture->selectLocalPickup($cart->id, 'alpha', 'p1', 'Проезд Альфа, 1');
        $afterSelectDelivery = ObservedPlacement::captureState($this->fixture, $chosen);
        $beforePlace = $afterSelectDelivery;

        $quoteException = null;
        $quoteTotal = null;
        try {
            $quote = Sales::carts()->quote($cart->id);
            $quoteTotal = $quote->total->amountMinor;
        } catch (QuoteFailed|DeliveryUnavailable $e) {
            self::assertExpectedPointRejection($e);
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
        $describedEx = ObservedPlacement::describeException($quoteException);

        if ($quoteException !== null) {
            self::assertSame(0, $after['ordersCount']);
            self::assertSame(0, $after['cartPlacementsCount']);
            self::assertSame(0, $after['reservationsCount']);
            self::assertSame(0, $after['outboxOrderPlacedCount']);
            self::assertSame(1, $after['onHand']);
            self::assertSame(0, $after['reserved']);
            self::assertSame(1, $after['available']);
        }

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'TwinPoint',
            'stage' => 'quote',
            'owner' => 'commerz (DeliverySelection) + commerz-shipping (DeliveryStage, DatabasePickupPointProvider)',
            'selectedPoint' => ['provider' => 'alpha', 'code' => 'p1', 'status' => 'disabled'],
            'activeTwinPoint' => ['provider' => 'beta', 'code' => 'p1', 'status' => 'active'],
            'quoteTotalMinor' => $quoteTotal,
            'quoteExceptionClass' => $describedEx['class'] ?? null,
            'quoteExceptionCode' => $describedEx['code'] ?? null,
            'quoteExceptionPreviousClass' => $describedEx['previousClass'] ?? null,
            'quoteExceptionPreviousCode' => $describedEx['previousCode'] ?? null,
            'databaseProviderFindReturnedProvider' => $fallbackPoint?->provider,
            'before' => $before,
            'afterSelectDelivery' => $afterSelectDelivery,
            'beforePlace' => $beforePlace,
            'after' => $after,
        ]);

        if ($quoteException === null) {
            self::fail(sprintf(
                '[TwinPoint] P6 diagnostic red (Commerz d76f5652, NOT J6 pass): Carts::quote() priced disabled alpha/p1 at %d minor RUB because DeliverySelection drops pickupPoint; DatabasePickupPointProvider::find("p1") fell back to active provider "%s".',
                (int) $quoteTotal,
                $fallbackPoint?->provider ?? 'null',
            ));
        }
    }

    public function test_equal_total_variant_swap_requires_reconfirmation(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);

        $cart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $chosen = $this->fixture->selectCourierWithSyntheticAddress($cart->id);
        $afterSelectDelivery = ObservedPlacement::captureState($this->fixture, $chosen);

        $quote = Sales::carts()->quote($cart->id);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $quote->total->amountMinor);

        // Swap v1 -> v2 at identical 1299.00 RUB between quote and place.
        $lineId = Sales::carts()->find($cart->id)->lines[0]->id;
        Sales::carts()->removeLine(new RemoveCartLine($cart->id, $lineId));
        Sales::carts()->addLine(new AddCartLine($cart->id, $this->fixture->mugV2, 1));

        $beforePlace = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));

        $order = null;
        $exception = null;
        try {
            $order = Sales::checkout()->place(new PlaceOrder(
                $cart->id,
                $quote->total,
                IdempotencyKey::of('p6-equal-total'),
            ));
        } catch (QuoteChanged|CartChanged $e) {
            self::assertContains($e->code(), ['sales.quote_changed', 'sales.cart_changed']);
            $exception = $e;
        }

        $fetchedOrder = $order !== null ? Sales::orders()->find($order->id) : null;
        $after = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        $v2Level = Inventory::stock()->level($this->fixture->mugV2Item, $this->fixture->locationId);
        $describedEx = ObservedPlacement::describeException($exception);

        if ($exception !== null) {
            self::assertSame(0, $after['ordersCount']);
            self::assertSame(0, $after['cartPlacementsCount']);
            self::assertSame(0, $after['reservationsCount']);
            self::assertSame(0, $after['outboxOrderPlacedCount']);
            self::assertSame(1, $after['onHand']);
            self::assertSame(0, $after['reserved']);
            self::assertSame(1, $after['available']);
            self::assertSame(1, $v2Level->onHand);
            self::assertSame(0, $v2Level->reserved);
            self::assertSame(1, $v2Level->available);
        }

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'EqualTotal',
            'stage' => 'place',
            'owner' => 'commerz-sales (OrderPlacement::prepare lacks termsHash/cartVersion check; ConfirmedCheckout missing)',
            'quotedSellable' => $this->observer->maskUuid('v1', (string) $this->fixture->mugV1),
            'placedSellable' => $fetchedOrder !== null ? $this->observer->maskUuid('v2', (string) $fetchedOrder->lines[0]->sellable) : null,
            'quoteTotalMinor' => $quote->total->amountMinor,
            'placedV2Stock' => ['onHand' => $v2Level->onHand, 'reserved' => $v2Level->reserved, 'available' => $v2Level->available],
            'order' => $fetchedOrder !== null ? $this->observer->describeOrder($fetchedOrder) : null,
            'exceptionClass' => $describedEx['class'] ?? null,
            'exceptionCode' => $describedEx['code'] ?? null,
            'before' => $before,
            'afterSelectDelivery' => $afterSelectDelivery,
            'beforePlace' => $beforePlace,
            'after' => $after,
        ]);

        if ($fetchedOrder !== null) {
            self::fail(sprintf(
                '[EqualTotal] P6 diagnostic red (Commerz d76f5652, NOT J6 pass): Checkout::place() accepted variant swap (quoted=%s, placed=%s) because expectedTotal (%d) stayed equal and no termsHash/cartVersion guard exists.',
                $this->observer->maskUuid('v1', (string) $this->fixture->mugV1),
                $this->observer->maskUuid('v2', (string) $fetchedOrder->lines[0]->sellable),
                $fetchedOrder->total->amountMinor,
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
        $chosen = $this->fixture->selectCourierWithSyntheticAddress($cart->id);
        $afterSelectDelivery = ObservedPlacement::captureState($this->fixture, $chosen);

        $quote = Sales::carts()->quote($cart->id);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $quote->total->amountMinor);
        $beforePlace = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));

        $key = IdempotencyKey::of('p6-shipping-baseline');
        $order = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, $key));
        self::assertSame(OrderState::Placed, $order->state);
        self::assertSame(PaymentState::Unpaid, $order->paymentState);
        self::assertSame(FulfillmentState::Unfulfilled, $order->fulfillmentState);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $order->total->amountMinor);

        $fetchedOrder = Sales::orders()->find($order->id);
        self::assertSame(OrderState::Placed, $fetchedOrder->state);
        self::assertSame(PaymentState::Unpaid, $fetchedOrder->paymentState);
        self::assertSame(FulfillmentState::Unfulfilled, $fetchedOrder->fulfillmentState);
        self::assertSame(ShopFixture::UNIT_PRICE_MINOR, $fetchedOrder->total->amountMinor);

        $afterPlaceCart = Sales::carts()->find($cart->id);
        $afterPlace = ObservedPlacement::captureState($this->fixture, $afterPlaceCart);
        self::assertSame(CartState::Converted, $afterPlaceCart->state);
        self::assertSame($beforePlace['cartVersion'], $afterPlaceCart->version, 'Legacy CartRows::convert preserves cart version without incrementing.');
        self::assertSame(1, $afterPlace['onHand']);
        self::assertSame(1, $afterPlace['reserved']);
        self::assertSame(0, $afterPlace['available']);
        self::assertSame(1, $afterPlace['ordersCount']);
        self::assertSame(1, $afterPlace['cartPlacementsCount']);
        self::assertSame(1, $afterPlace['reservationsCount']);
        self::assertSame(1, $afterPlace['outboxOrderPlacedCount']);

        // Lost reply + disable shipping method -> replay with same key returns identical order without re-checking availability.
        Shipping::methods()->disable(new DisableMethod($this->fixture->courierMethodId));
        $replayed = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, $key));
        self::assertTrue($replayed->id->equals($order->id));
        self::assertSame(OrderState::Placed, $replayed->state);

        $afterReplayBeforeCancel = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        self::assertSame($afterPlace, $afterReplayBeforeCancel);

        // New key on converted cart -> CartAlreadyPlaced (sales.cart_already_placed).
        $alreadyPlacedCode = null;
        try {
            Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, IdempotencyKey::of('p6-shipping-second-key')));
        } catch (CartAlreadyPlaced $e) {
            $alreadyPlacedCode = $e->code();
        }
        self::assertSame('sales.cart_already_placed', $alreadyPlacedCode);

        // Same key with different expectedTotal -> IdempotencyConflict (common.idempotency_conflict).
        $conflictCode = null;
        try {
            Sales::checkout()->place(new PlaceOrder($cart->id, Money::ofMinor(129899, ShopFixture::CURRENCY), $key));
        } catch (IdempotencyConflict $e) {
            $conflictCode = $e->code();
        }
        self::assertSame('common.idempotency_conflict', $conflictCode);

        // Cancel order -> stock returns to 1/0/1; legacy Checkout::place replay reads current OrderView (Cancelled).
        $cancelled = Sales::orders()->cancel(new CancelOrder($order->id, CancelReason::Customer));
        self::assertSame(OrderState::Cancelled, $cancelled->state);
        $afterCancel = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        self::assertSame(1, $afterCancel['onHand']);
        self::assertSame(0, $afterCancel['reserved']);
        self::assertSame(1, $afterCancel['available']);

        $replayedAfterCancel = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, $key));
        self::assertTrue($replayedAfterCancel->id->equals($order->id));
        self::assertSame(OrderState::Cancelled, $replayedAfterCancel->state);
        $afterReplayAfterCancel = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        self::assertSame(1, $afterReplayAfterCancel['ordersCount']);
        self::assertSame(1, $afterReplayAfterCancel['reservationsCount']);
        self::assertSame(1, $afterReplayAfterCancel['outboxOrderPlacedCount']);

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'ShippingBaselineAndLostReply',
            'stage' => 'completed',
            'owner' => 'baseline_pass_legacy_place',
            'legacySemanticsObserved' => 'Checkout::place stores order_id in cmz_operation_receipts and re-reads current OrderView (Cancelled after cancel); CartRows::convert does not increment cartVersion',
            'c7DivergenceOwner' => 'commerz-sales (OrderPlacement::place / CartRows::convert) + commerz (OperationReceipts); ConfirmedCheckout absent in d76f5652',
            'c7ImmutableReceiptCheckStatus' => 'deferred_to_T14',
            'before' => $before,
            'afterSelectDelivery' => $afterSelectDelivery,
            'beforePlace' => $beforePlace,
            'afterPlace' => $afterPlace,
            'afterReplayBeforeCancel' => $afterReplayBeforeCancel,
            'afterCancel' => $afterCancel,
            'afterReplayAfterCancel' => $afterReplayAfterCancel,
            'cartAlreadyPlacedCode' => $alreadyPlacedCode,
            'idempotencyConflictCode' => $conflictCode,
            'originalPlace' => $this->observer->describeOrder($order),
            'orderAfterPlace' => $this->observer->describeOrder($fetchedOrder),
            'replayBeforeCancel' => $this->observer->describeOrder($replayed),
            'afterCancelOrder' => $this->observer->describeOrder($cancelled),
            'replayAfterCancel' => $this->observer->describeOrder($replayedAfterCancel),
        ]);
    }

    public function test_courier_without_shipping_address_is_rejected(): void
    {
        $before = ObservedPlacement::captureState($this->fixture);

        $cart = $this->fixture->createCartWithItem($this->fixture->mugV1, 1);
        $chosen = Sales::carts()->selectDelivery(new SelectDelivery(
            $cart->id,
            ShopFixture::COURIER_METHOD,
            DeliveryMode::Shipping,
        ));
        $afterSelectDelivery = ObservedPlacement::captureState($this->fixture, $chosen);
        $beforePlace = $afterSelectDelivery;

        $quoteException = null;
        try {
            Sales::carts()->quote($cart->id);
        } catch (ShippingAddressRequired $e) {
            $quoteException = $e;
        }
        self::assertInstanceOf(ShippingAddressRequired::class, $quoteException);
        self::assertSame('sales.shipping_address_required', $quoteException->code());

        $placeException = null;
        try {
            Sales::checkout()->place(new PlaceOrder(
                $cart->id,
                Money::ofMinor(ShopFixture::UNIT_PRICE_MINOR, ShopFixture::CURRENCY),
                IdempotencyKey::of('p6-courier-without-address'),
            ));
        } catch (ShippingAddressRequired $e) {
            $placeException = $e;
        }
        self::assertInstanceOf(ShippingAddressRequired::class, $placeException);
        self::assertSame('sales.shipping_address_required', $placeException->code());

        $after = ObservedPlacement::captureState($this->fixture, Sales::carts()->find($cart->id));
        self::assertSame(0, $after['ordersCount']);
        self::assertSame(0, $after['cartPlacementsCount']);
        self::assertSame(0, $after['reservationsCount']);
        self::assertSame(0, $after['outboxOrderPlacedCount']);
        self::assertSame(1, $after['onHand']);
        self::assertSame(0, $after['reserved']);
        self::assertSame(1, $after['available']);
        self::assertSame(CartState::Open->value, $after['cartState']);

        $describedQuoteEx = ObservedPlacement::describeException($quoteException);
        $describedPlaceEx = ObservedPlacement::describeException($placeException);

        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'CourierWithoutAddress',
            'stage' => 'quote_and_place',
            'owner' => 'baseline_pass',
            'before' => $before,
            'afterSelectDelivery' => $afterSelectDelivery,
            'beforePlace' => $beforePlace,
            'after' => $after,
            'quoteExceptionClass' => $describedQuoteEx['class'] ?? null,
            'quoteExceptionCode' => $describedQuoteEx['code'] ?? null,
            'placeExceptionClass' => $describedPlaceEx['class'] ?? null,
            'placeExceptionCode' => $describedPlaceEx['code'] ?? null,
        ]);
    }

    private static function assertExpectedPointRejection(CommerzException $e): void
    {
        if ($e instanceof QuoteFailed) {
            self::assertSame('quotes.failed', $e->code());
            self::assertSame('delivery', $e->stage);
            self::assertSame('method_unavailable', $e->reason);
            $prev = $e->getPrevious();
            self::assertInstanceOf(DeliveryUnavailable::class, $prev);
            self::assertSame('shipping.delivery_unavailable', $prev->code());

            return;
        }

        if ($e instanceof DeliveryUnavailable) {
            self::assertSame('shipping.delivery_unavailable', $e->code());

            return;
        }

        self::fail(sprintf(
            'Unexpected point rejection exception %s [%s]: expected QuoteFailed(delivery/method_unavailable -> DeliveryUnavailable) or DeliveryUnavailable.',
            $e::class,
            $e->code(),
        ));
    }
}
