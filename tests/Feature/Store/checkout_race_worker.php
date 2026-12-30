<?php

declare(strict_types=1);

use Commerz\Catalog\CatalogServiceProvider;
use Commerz\CommerzServiceProvider;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\InventoryServiceProvider;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Pricing\PricingServiceProvider;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\SalesServiceProvider;
use Commerz\Shipping\ShippingServiceProvider;
use Commerz\Stores\Data\ChannelId;
use FlexStore\Core\StoreCoreServiceProvider;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Tests\Support\TestEnvironment;

$specArg = $_SERVER['argv'][1] ?? null;
$raw = is_string($specArg) && is_file($specArg) ? file_get_contents($specArg) : stream_get_contents(STDIN);
if (! is_string($raw) || trim($raw) === '') {
    fwrite(STDERR, "Missing stdin spec\n");
    exit(2);
}

/** @var array<string, mixed> $spec */
$spec = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
$root = dirname(__DIR__, 3);
require_once $root.'/vendor/autoload.php';

$pg = TestEnvironment::pgConnectionConfig('app');
$pg['search_path'] = (string) $spec['schema'];

$app = new Application($root);
$app->singleton('config', static fn (): Repository => new Repository([
    'app' => ['env' => 'testing', 'locale' => 'ru', 'fallback_locale' => 'ru', 'key' => 'base64:'.base64_encode(str_repeat('k', 32))],
    'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => $pg]],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]]],
    'commerz' => ['connection' => 'pgsql', 'table_prefix' => 'cmz_', 'stock' => 'inventory'],
    'commerz-sales' => ['checkout' => ['require_delivery' => true, 'multi_seller_split' => false], 'orders' => ['payment_due_minutes' => null]],
    'store' => ['testMode' => true, 'sandbox_mode' => true, 'salesOpen' => true],
]));
$app->register(EventServiceProvider::class);
$app->register(FilesystemServiceProvider::class);
$app->register(DatabaseServiceProvider::class);
$app->register(CacheServiceProvider::class);
$app->register(CommerzServiceProvider::class);
$app->register(CatalogServiceProvider::class);
$app->register(PricingServiceProvider::class);
$app->register(InventoryServiceProvider::class);
$app->register(ShippingServiceProvider::class);
$app->register(SalesServiceProvider::class);
$app->register(StoreCoreServiceProvider::class);

Container::setInstance($app);
Facade::clearResolvedInstances();
Facade::setFacadeApplication($app);

$app->boot();

DB::statement('SET search_path TO '.$spec['schema'].', public');
$pidRow = DB::selectOne('select pg_backend_pid() as pid');
$rawPid = is_object($pidRow) && property_exists($pidRow, 'pid') ? $pidRow->pid : 0;
$pgPid = is_int($rawPid) || is_string($rawPid) ? (int) $rawPid : 0;

$readyFile = $spec['barrierDir'].'/ready.'.$spec['workerId'];
$tmpFile = $readyFile.'.tmp';
file_put_contents($tmpFile, json_encode(['workerId' => $spec['workerId'], 'pgPid' => $pgPid], JSON_THROW_ON_ERROR));
rename($tmpFile, $readyFile);

$goFile = $spec['barrierDir'].'/go';
$deadline = hrtime(true) + 15_000_000_000;
while (! is_file($goFile)) {
    if (hrtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout\n");
        exit(3);
    }
    usleep(500);
}

$out = [
    'workerId' => $spec['workerId'],
    'pgPid' => $pgPid,
    'outcome' => 'ok',
    'status' => null,
    'orderId' => null,
    'eventId' => null,
    'cartVersion' => null,
    'convertedCartVersion' => null,
    'rejectionCode' => null,
    'replayed' => null,
    'error' => null,
];

try {
    if ($spec['mode'] === 'confirm') {
        /** @var array<string, string> $aliases */
        $aliases = [];
        if (is_array($spec['aliases'] ?? null)) {
            foreach ($spec['aliases'] as $sellableKey => $aliasValue) {
                if (is_string($sellableKey) && is_string($aliasValue)) {
                    $aliases[$sellableKey] = $aliasValue;
                }
            }
        }
        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: new CartId((string) $spec['cartId']),
            offerId: (string) $spec['offerId'],
            cartVersion: (int) $spec['cartVersion'],
            termsHash: (string) $spec['termsHash'],
            expectedTotal: Money::ofMinor((int) $spec['totalMinor'], (string) $spec['currency']),
            idempotencyKey: IdempotencyKey::of((string) $spec['idempotencyKey']),
            scopeRef: (string) $spec['scopeRef'],
            subjectRef: (string) $spec['subjectRef'],
            testMode: true,
            aliases: $aliases,
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        $out['status'] = $receipt->status;
        $out['orderId'] = $receipt->orderId?->value;
        $out['eventId'] = $receipt->eventId;
        $out['cartVersion'] = $receipt->cartVersion;
        $out['convertedCartVersion'] = $receipt->convertedCartVersion;
        $out['rejectionCode'] = $receipt->rejectionCode;
        $out['replayed'] = $receipt->replayed;
    } elseif ($spec['mode'] === 'price') {
        $app->make(Transactions::class)->run(static function () use ($app, $spec): void {
            $app->make(SaleTermsGuard::class)->exclusive();
            $rub = Currency::of((string) $spec['currency']);
            $channel = new ChannelId((string) $spec['channelId']);
            $list = Pricing::priceLists()->create(new CreatePriceList(
                (string) $spec['priceListCode'],
                'Priority Price List',
                $rub,
                [$channel],
                priority: (int) $spec['priority'],
            ));
            Pricing::prices()->set(new SetPrice(
                $list->id,
                SellableRef::fromString((string) $spec['sellable']),
                Money::ofMinor((int) $spec['newPriceMinor'], $rub),
            ));
        });
    }
} catch (Throwable $e) {
    $out['outcome'] = 'error';
    $out['error'] = $e::class.': '.$e->getMessage();
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
