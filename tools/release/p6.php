<?php

declare(strict_types=1);

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\Context\CommerceContext;
use Commerz\Facades\Commerz;
use Commerz\Identity\IdempotencyKey;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Locations\Data\CreateLocation;
use Commerz\Inventory\Sources\Data\AssignSource;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Ports\Promotions\Contracts\PromotionUsage;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Pricing\Taxes\Data\DefineTaxClass;
use Commerz\Pricing\Taxes\Data\DefineTaxZone;
use Commerz\Pricing\Taxes\Data\SetTaxRate;
use Commerz\Pricing\Taxes\Data\TaxZoneMember;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Facades\Sales;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

$cwd = getcwd();
if ($cwd === false) {
    throw new RuntimeException('missing cwd');
}
require $cwd.'/vendor/autoload.php';
$app = require $cwd.'/bootstrap/app.php';
assert($app instanceof Application);
$app->make(Kernel::class)->bootstrap();
echo "Diagnostic P6 only. J6 not executed.\n";
foreach ([PromotionUsage::class, Checkout::class] as $contract) {
    try {
        echo $contract, ' => ', $app->make($contract)::class, "\n";
    } catch (Throwable $e) {
        echo $e::class, ': ', $e->getMessage(), "\n";
        exit(2);
    }
}

if (! $app->environment('testing') || ! in_array(getenv('DB_HOST'), ['t01-store', 't01-full'], true)
    || DB::connection()->getDatabaseName() !== 'store') {
    throw new RuntimeException('isolated store required');
}
DB::beginTransaction();
try {
    $rub = Currency::of('RUB');
    $name = LocalizedText::of('ru', 'Кружка');
    $store = Commerz::stores()->create(new CreateStore('shop', 'Shop', $rub));
    $channel = Commerz::channels()->create(new CreateChannel($store->id, 'retail', 'Retail', [$rub], ['ru'], pricesIncludeTax: true))->id;
    $type = Catalog::productTypes()->create(new CreateProductType('mugs', $name));
    $product = Catalog::products()->create(new CreateProduct($type->id, 'mug', $name));
    $mug = Catalog::variants()->create(new CreateVariant($product->id, 'MUG', weightGrams: 400));
    Catalog::listings()->publish(new PublishProduct($product->id, $channel));
    $location = Inventory::locations()->create(new CreateLocation('msk', 'Moscow'))->id;
    Inventory::sources()->assign(new AssignSource($channel, $location, 100));
    $item = Inventory::items()->create(new CreateStockItem('MUG'))->id;
    Inventory::items()->link(new LinkSellable($mug->sellable, $item, 1));
    Inventory::stock()->receive(new ReceiveStock($item, $location, 1));
    $list = Pricing::priceLists()->create(new CreatePriceList('retail', 'Retail', $rub, [$channel]));
    Pricing::prices()->set(new SetPrice($list->id, $mug->sellable, Money::of('1299.00', 'RUB')));
    Pricing::taxes()->defineClass(new DefineTaxClass('standard', 'Standard'));
    Pricing::taxes()->defineZone(new DefineTaxZone('ru', 'Russia', [new TaxZoneMember('RU')]));
    Pricing::taxes()->setRate(new SetTaxRate('standard', 'ru', 0, 'vat'));
    $zone = Shipping::zones()->create(new CreateZone('ru', 'Russia', [ZoneMember::country('RU')]));
    $carts = Sales::carts();
    foreach ([DeliveryMode::LocalPickup, DeliveryMode::PickupPoint] as $mode) {
        $code = $mode->value;
        $address = new Address('RU', city: 'Moscow', lines: ['Point '.$code]);
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint('manual', $code, $name, $address, $mode));
        Shipping::methods()->create(new CreateMethod($code, $name, 'manual', [$channel], [
            new ZoneRate($zone->id, $rub, new RateSpec('flat', ['amount' => Money::of('0.00', 'RUB')]), taxIncluded: true),
        ], mode: $mode));
        $cart = $carts->create(new CreateCart(CommerceContext::for($channel, $rub, 'ru')));
        $carts->addLine(new AddCartLine($cart->id, $mug->sellable, 1));
        $point = new PickupPointDestination($code, 'manual', $mode, $address);
        $chosen = $carts->selectDelivery(new SelectDelivery($cart->id, $code, $mode, $point));
        $quote = $carts->quote($cart->id);
        echo json_encode([$code, $chosen->pickupPoint?->pointId, $chosen->shippingAddress, $quote->total->amountMinor]), "\n";
        if ($chosen->pickupPoint?->pointId !== $code || $chosen->shippingAddress !== null
            || $quote->total->amountMinor !== 129900) {
            throw new RuntimeException('unexpected pickup quote');
        }
        try {
            Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, IdempotencyKey::of('p6-'.$code)));
            throw new RuntimeException('placement changed, re-evaluate J6');
        } catch (ShippingAddressRequired $e) {
            if (DB::table('cmz_orders')->exists()) {
                throw new RuntimeException('order persisted after refusal', $e->getCode(), $e);
            }
            echo $e::class, ' ', $e->getMessage(), ' orders=', DB::table('cmz_orders')->count(), "\n";
        }
    }
} finally {
    DB::rollBack();
}
// Keep the diagnostic refusal distinct from successful order placement.
exit(6);
