<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Errors\CommerzException;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Ports\Delivery\Contracts\DeliveryOptions;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Prices\Contracts\PriceResolver;
use Commerz\Ports\Promotions\Contracts\PromotionUsage;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Contracts\StockReservations;
use Commerz\Ports\Taxes\Contracts\TaxEngine;
use Commerz\Quotes\Data\DeliveryCharge;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Orders\Data\OrderView;
use Commerz\Shipping\PickupPoints\Contracts\PickupPoints;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Normalizes P6 probe inputs, stock/order/outbox states, and lock/timing traces across
 * minimal Store and control Full runs (masking generated UUIDs by role).
 */
final class ObservedPlacement
{
    /** @var array<string, string> */
    private array $uuidRoles = [];

    public static function evidenceDir(): ?string
    {
        $dir = getenv('P6_EVIDENCE_DIR');

        return is_string($dir) && $dir !== '' ? rtrim($dir, '/') : null;
    }

    public static function profileLabel(Application $app): string
    {
        $label = getenv('P6_PROFILE_LABEL');
        if (is_string($label) && $label !== '') {
            return $label;
        }

        $lock = getcwd() . '/composer.lock';
        if (is_file($lock)) {
            $data = json_decode((string) file_get_contents($lock), true);
            foreach ($data['packages'] ?? [] as $pkg) {
                if (($pkg['name'] ?? null) === 'axiomasoft/commerz-full') {
                    return 'full';
                }
            }
        }

        return 'store';
    }

    public static function recordEnvironment(Application $app): void
    {
        $dir = self::evidenceDir();
        if ($dir === null) {
            return;
        }

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $profile = self::profileLabel($app);
        $lockPath = getcwd() . '/composer.lock';
        $planPath = getcwd() . '/bootstrap/plan.json';
        $installedPath = getcwd() . '/vendor/composer/installed.json';

        $commerzPackages = [];
        if (is_file($installedPath)) {
            $installed = json_decode((string) file_get_contents($installedPath), true);
            foreach ($installed['packages'] ?? [] as $pkg) {
                $name = (string) ($pkg['name'] ?? '');
                if (str_starts_with($name, 'axiomasoft/commerz')) {
                    $commerzPackages[$name] = [
                        'version' => $pkg['version'] ?? null,
                        'reference' => $pkg['dist']['reference'] ?? null,
                        'shasum' => $pkg['dist']['shasum'] ?? null,
                    ];
                }
            }
            ksort($commerzPackages);
        }

        $contracts = [
            PriceResolver::class,
            StockAvailability::class,
            StockReservations::class,
            DeliveryOptions::class,
            PickupPoints::class,
            Checkout::class,
            PromotionUsage::class,
            TaxEngine::class,
            Sellables::class,
        ];

        $bindings = [];
        foreach ($contracts as $contract) {
            $bindings[$contract] = $app->make($contract)::class;
        }

        $pgVersion = DB::selectOne('select version() as v')?->v ?? null;

        $record = [
            'profile' => $profile,
            'phpVersion' => PHP_VERSION,
            'pgVersion' => $pgVersion,
            'dbHost' => getenv('DB_HOST') ?: null,
            'composerLockSha256' => is_file($lockPath) ? hash_file('sha256', $lockPath) : null,
            'planSha256' => is_file($planPath) ? hash_file('sha256', $planPath) : null,
            'bindings' => $bindings,
            'commerzPackages' => $commerzPackages,
        ];

        $file = $dir . '/environment.json';
        $existing = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $existing[$profile] = $record;
        file_put_contents($file, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    public function maskUuid(string $role, string $uuid): string
    {
        if (! isset($this->uuidRoles[$uuid])) {
            $this->uuidRoles[$uuid] = '<' . $role . '>';
        }

        return $this->uuidRoles[$uuid];
    }

    /**
     * @return array<string, mixed>
     */
    public static function captureState(ShopFixture $fixture, ?CartView $cart = null): array
    {
        $level = Inventory::stock()->level($fixture->mugV1Item, $fixture->locationId);

        return [
            'onHand' => $level->onHand,
            'reserved' => $level->reserved,
            'available' => $level->available,
            'ordersCount' => (int) DB::table('cmz_orders')->count(),
            'cartPlacementsCount' => (int) DB::table('cmz_cart_placements')->count(),
            'reservationsCount' => (int) DB::table('cmz_stock_reservations')->count(),
            'outboxOrderPlacedCount' => (int) DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count(),
            'cartState' => $cart?->state->value,
            'cartVersion' => $cart?->version,
            'cartDeliveryMethod' => $cart?->deliveryMethod,
            'cartPickupPoint' => $cart?->pickupPoint === null ? null : [
                'provider' => $cart->pickupPoint->provider,
                'code' => $cart->pickupPoint->pointId,
                'mode' => $cart->pickupPoint->mode->value,
                'addressLines' => $cart->pickupPoint->address->lines,
            ],
            'cartShippingAddress' => self::describeAddress($cart?->shippingAddress),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function describeAddress(?Address $address): ?array
    {
        if ($address === null) {
            return null;
        }

        return [
            'country' => $address->country,
            'city' => $address->city,
            'lines' => $address->lines,
        ];
    }

    /**
     * Dynamically inspects DeliveryCharge fields without hardcoding snapshot presence.
     *
     * @return array<string, mixed>|null
     */
    public static function describeDeliveryCharge(?DeliveryCharge $charge): ?array
    {
        if ($charge === null) {
            return null;
        }

        $vars = get_object_vars($charge);
        $candidateSnapshotKeys = ['pickupPoint', 'pickup_point', 'pointId', 'pointCode', 'provider', 'mode', 'pointAddress', 'address'];
        $presentSnapshot = [];
        foreach ($candidateSnapshotKeys as $key) {
            if (array_key_exists($key, $vars) && $vars[$key] !== null) {
                $presentSnapshot[$key] = self::normalizeSnapshotValue($vars[$key]);
            }
        }

        $expectedFields = ['provider', 'pointCode', 'mode', 'pointAddress'];
        $missingFields = $presentSnapshot === [] ? $expectedFields : array_values(array_filter(
            $expectedFields,
            static fn (string $field): bool => ! self::snapshotHasField($presentSnapshot, $field),
        ));

        return [
            'methodCode' => $charge->methodCode,
            'name' => $charge->name,
            'carrier' => $charge->carrier,
            'priceMinor' => $charge->price->amountMinor,
            'taxIncluded' => $charge->taxIncluded,
            'availableFields' => array_keys($vars),
            'hasPickupPointSnapshot' => $presentSnapshot !== [] && $missingFields === [],
            'pickupPointSnapshot' => $presentSnapshot !== [] ? $presentSnapshot : null,
            'missingSnapshotFields' => $missingFields,
        ];
    }

    /**
     * @return array{provider: string, code: string, mode: string, address: array{country: string, city: ?string, lines: list<string>}}
     */
    public static function normalizePointDestination(PickupPointDestination $point): array
    {
        return [
            'provider' => $point->provider,
            'code' => $point->pointId,
            'mode' => $point->mode->value,
            'address' => self::describeAddress($point->address),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function describeOrder(OrderView $order): array
    {
        $orderVars = get_object_vars($order);
        $orderSnapshot = null;
        foreach (['pickupPoint', 'pickup_point', 'deliveryDestination', 'pickupPointSnapshot'] as $prop) {
            if (array_key_exists($prop, $orderVars) && $orderVars[$prop] !== null) {
                $orderSnapshot = self::normalizeSnapshotValue($orderVars[$prop]);
                break;
            }
        }

        $delivery = self::describeDeliveryCharge($order->delivery);
        $normalizedSnapshot = self::extractNormalizedSnapshot($orderSnapshot ?? ($delivery['pickupPointSnapshot'] ?? null));
        $hasSnapshot = self::isCompletePointSnapshot($normalizedSnapshot);

        return [
            'orderId' => $this->maskUuid('order', $order->id->value),
            'state' => $order->state->value,
            'paymentState' => $order->paymentState->value,
            'fulfillmentState' => $order->fulfillmentState->value,
            'totalMinor' => $order->total->amountMinor,
            'currency' => $order->currency->code,
            'lineSellables' => array_map(
                fn ($line): string => $this->maskUuid('sellable', (string) $line->sellable),
                $order->lines,
            ),
            'shippingAddress' => self::describeAddress($order->shippingAddress),
            'delivery' => $delivery,
            'orderPickupPointSnapshot' => $orderSnapshot,
            'normalizedPickupPointSnapshot' => $normalizedSnapshot,
            'hasPickupPointSnapshot' => $hasSnapshot,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function describeException(?Throwable $e): ?array
    {
        if ($e === null) {
            return null;
        }

        $prev = $e->getPrevious();

        return [
            'class' => $e::class,
            'code' => $e instanceof CommerzException ? $e->code() : null,
            'message' => $e->getMessage(),
            'previousClass' => $prev !== null ? $prev::class : null,
            'previousCode' => $prev instanceof CommerzException ? $prev->code() : null,
        ];
    }

    private static function normalizeSnapshotValue(mixed $value): mixed
    {
        if ($value instanceof PickupPointDestination) {
            return [
                'provider' => $value->provider,
                'code' => $value->pointId,
                'mode' => $value->mode->value,
                'address' => self::describeAddress($value->address),
                'name' => $value->name,
            ];
        }

        if ($value instanceof Address) {
            return self::describeAddress($value);
        }

        if (is_object($value)) {
            return get_object_vars($value);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private static function snapshotHasField(array $snapshot, string $field): bool
    {
        if (isset($snapshot[$field])) {
            return true;
        }

        foreach (['pickupPoint', 'pickup_point'] as $nestedKey) {
            $nested = $snapshot[$nestedKey] ?? null;
            if (is_array($nested)) {
                if (isset($nested[$field])) {
                    return true;
                }
                if ($field === 'pointCode' && (isset($nested['code']) || isset($nested['pointId']))) {
                    return true;
                }
                if ($field === 'pointAddress' && isset($nested['address'])) {
                    return true;
                }
            }
        }

        return $field === 'pointCode' && (isset($snapshot['pointId']) || isset($snapshot['code']));
    }

    /**
     * @return array{provider: ?string, code: ?string, mode: ?string, address: ?array{country: ?string, city: ?string, lines: list<string>}}|null
     */
    private static function extractNormalizedSnapshot(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $candidate = $raw;
        foreach (['pickupPoint', 'pickup_point'] as $nestedKey) {
            if (isset($raw[$nestedKey]) && is_array($raw[$nestedKey])) {
                $candidate = $raw[$nestedKey];
                break;
            }
        }

        $provider = is_string($candidate['provider'] ?? null) ? $candidate['provider'] : null;
        $code = null;
        foreach (['code', 'pointId', 'pointCode'] as $codeKey) {
            if (is_string($candidate[$codeKey] ?? null)) {
                $code = $candidate[$codeKey];
                break;
            }
        }

        $mode = null;
        if (is_string($candidate['mode'] ?? null)) {
            $mode = $candidate['mode'];
        } elseif (($candidate['mode'] ?? null) instanceof \BackedEnum) {
            $mode = (string) $candidate['mode']->value;
        }

        $rawAddress = $candidate['address'] ?? $candidate['pointAddress'] ?? null;
        $address = null;
        if (is_array($rawAddress)) {
            $address = [
                'country' => is_string($rawAddress['country'] ?? null) ? $rawAddress['country'] : null,
                'city' => is_string($rawAddress['city'] ?? null) ? $rawAddress['city'] : null,
                'lines' => array_values(array_filter(
                    is_array($rawAddress['lines'] ?? null) ? $rawAddress['lines'] : [],
                    'is_string',
                )),
            ];
        }

        if ($provider === null && $code === null && $mode === null && $address === null) {
            return null;
        }

        return [
            'provider' => $provider,
            'code' => $code,
            'mode' => $mode,
            'address' => $address,
        ];
    }

    /**
     * @param  array{provider: ?string, code: ?string, mode: ?string, address: ?array{country: ?string, city: ?string, lines: list<string>}}|null  $snapshot
     */
    private static function isCompletePointSnapshot(?array $snapshot): bool
    {
        if ($snapshot === null) {
            return false;
        }

        return is_string($snapshot['provider']) && $snapshot['provider'] !== ''
            && is_string($snapshot['code']) && $snapshot['code'] !== ''
            && is_string($snapshot['mode']) && $snapshot['mode'] !== ''
            && is_array($snapshot['address'])
            && $snapshot['address']['lines'] !== [];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function appendCase(Application $app, array $entry): void
    {
        $dir = self::evidenceDir();
        if ($dir === null) {
            return;
        }

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $payload = ['profile' => self::profileLabel($app)] + $entry;
        file_put_contents(
            $dir . '/cases.jsonl',
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            FILE_APPEND,
        );
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     */
    public static function appendLocks(array $rows): void
    {
        $dir = self::evidenceDir();
        if ($dir === null || $rows === []) {
            return;
        }

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $file = $dir . '/locks.csv';
        $needsHeader = ! is_file($file) || filesize($file) === 0;
        $fh = fopen($file, 'ab');
        if ($fh === false) {
            return;
        }

        try {
            $headers = array_keys($rows[0]);
            if ($needsHeader) {
                fputcsv($fh, $headers, escape: '');
            }
            foreach ($rows as $row) {
                fputcsv($fh, array_values($row), escape: '');
            }
        } finally {
            fclose($fh);
        }
    }
}
