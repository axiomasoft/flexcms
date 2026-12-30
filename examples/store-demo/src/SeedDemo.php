<?php

declare(strict_types=1);

namespace Examples\StoreDemo;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\Routes\Data\AssignCanonicalSlug;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\Facades\Commerz;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Locations\Data\CreateLocation;
use Commerz\Inventory\Sources\Data\AssignSource;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Pricing\Taxes\Data\DefineTaxClass;
use Commerz\Pricing\Taxes\Data\DefineTaxZone;
use Commerz\Pricing\Taxes\Data\SetTaxRate;
use Commerz\Pricing\Taxes\Data\TaxZoneMember;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Data\DemoRefs;

final readonly class SeedDemo
{
    public function __construct(private StoreBinding $binding, private SaleTermsGuard $guard) {}

    /** The caller owns the installation lock, ExecutionContext, transaction and step journal. */
    public function run(ExecutionContext $context): DemoRefs
    {
        $this->binding->assertSite($context);
        $this->binding->assertTransaction();
        $this->guard->exclusive();
        $this->binding->assertFreePath($context);

        $currencyCode = (string) config('store.currency', 'RUB');
        $storeCode = (string) config('store.store', 'shop1');
        $channelCode = (string) config('store.channel', 'retail');
        $sku = (string) config('store.sku', 'MUG-01');
        $slug = (string) config('store.slug', 'shop/cup');

        $rub = Currency::of($currencyCode);
        $ru = static fn (string $text): LocalizedText => LocalizedText::of($context->locale, $text);
        $store = Commerz::stores()->create(new CreateStore($storeCode, 'Магазин', $rub));
        $channel = Commerz::channels()->create(new CreateChannel(
            $store->id,
            $channelCode,
            'Розница',
            [$rub],
            [$context->locale],
            pricesIncludeTax: true,
        ))->id;
        $type = Catalog::productTypes()->create(new CreateProductType('mugs', $ru('Кружки')));
        $product = Catalog::products()->create(new CreateProduct($type->id, 'cup', $ru('Кружка')));
        $variant = Catalog::variants()->create(new CreateVariant($product->id, $sku, weightGrams: 400));
        Catalog::listings()->publish(new PublishProduct($product->id, $channel));
        Catalog::routes()->assignCanonical(new AssignCanonicalSlug(
            $channel,
            $context->locale,
            $slug,
            'product',
            $product->id->value,
        ));

        $prices = Pricing::priceLists()->create(new CreatePriceList('retail', 'Розница', $rub, [$channel]));
        Pricing::prices()->set(new SetPrice($prices->id, $variant->sellable, Money::ofMinor(129900, $rub)));
        Pricing::taxes()->defineClass(new DefineTaxClass('standard', 'Основной'));
        Pricing::taxes()->defineZone(new DefineTaxZone('ru', 'Россия', [new TaxZoneMember('RU')]));
        Pricing::taxes()->setRate(new SetTaxRate('standard', 'ru', 0, 'demo'));

        $zone = Shipping::zones()->create(new CreateZone('ru', 'Россия', [ZoneMember::country('RU')]));
        $pickup = config('store.pickup', ['provider' => 'local', 'code' => 'p1']);
        $provider = is_array($pickup) && is_string($pickup['provider'] ?? null) ? $pickup['provider'] : 'local';
        $code = is_array($pickup) && is_string($pickup['code'] ?? null) ? $pickup['code'] : 'p1';
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            $provider,
            $code,
            $ru('Пункт 1'),
            new Address('RU', city: 'Тестград', lines: ['Проезд Макетов, 1']),
            DeliveryMode::LocalPickup,
            openingHours: '10–18',
        ));
        $rate = new ZoneRate($zone->id, $rub, new RateSpec('flat', ['amount' => Money::zero($rub)]), taxIncluded: true);
        $method = Shipping::methods()->create(new CreateMethod(
            'pickup',
            $ru('Самовывоз'),
            'manual',
            [$channel],
            [$rate],
            mode: DeliveryMode::LocalPickup,
        ));

        $location = Inventory::locations()->create(new CreateLocation('msk', 'Склад'))->id;
        Inventory::sources()->assign(new AssignSource($channel, $location, 100));
        $item = Inventory::items()->create(new CreateStockItem($variant->sku))->id;
        Inventory::items()->link(new LinkSellable($variant->sellable, $item, 1));
        Inventory::stock()->receive(new ReceiveStock($item, $location, 1));
        $this->binding->assertTransaction();

        return new DemoRefs(
            $store->id->value,
            $channel->value,
            $product->id->value,
            (string) $variant->sellable,
            $prices->id->value,
            $item->value,
            $location->value,
            $method->id->value,
            true,
        );
    }
}
