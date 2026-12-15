<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Inventory\Facades\Inventory;
use Commerz\Ports\Delivery\Contracts\DeliveryOptions;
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
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function describeDeliveryCharge(?DeliveryCharge $charge): ?array
    {
        if ($charge === null) {
            return null;
        }

        return [
            'methodCode' => $charge->methodCode,
            'name' => $charge->name,
            'carrier' => $charge->carrier,
            'priceMinor' => $charge->price->amountMinor,
            'taxIncluded' => $charge->taxIncluded,
            'hasPickupPointSnapshot' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function describeOrder(OrderView $order): array
    {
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
            'shippingAddress' => $order->shippingAddress === null ? null : [
                'country' => $order->shippingAddress->country,
                'city' => $order->shippingAddress->city,
                'lines' => $order->shippingAddress->lines,
            ],
            'delivery' => self::describeDeliveryCharge($order->delivery),
        ];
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
