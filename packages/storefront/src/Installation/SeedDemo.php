<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Installation;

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
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\SiteScope;
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Data\DemoRefs;

final readonly class SeedDemo
{
    public function __construct(private StoreBinding $binding, private SaleTermsGuard $guard) {}

    /** The caller owns the installation lock, WorkScope, transaction and step journal. */
    public function run(SiteScope $site, VerifiedInstall $install): DemoRefs
    {
        if ($install->account() !== $site->accountId || $install->installationId !== $site->installationId) {
            throw new Denied;
        }
        $this->binding->assertSite($site);
        $this->binding->assertTransaction();
        $this->guard->exclusive();
        $this->binding->assertFreePath($site);

        $rub = Currency::of(config('storefront.currency'));
        $ru = static fn (string $text): LocalizedText => LocalizedText::of($site->locale, $text);
        $store = Commerz::stores()->create(new CreateStore(config('storefront.store'), 'Магазин', $rub));
        $channel = Commerz::channels()->create(new CreateChannel(
            $store->id, config('storefront.channel'), 'Розница', [$rub], [$site->locale], pricesIncludeTax: true,
        ))->id;
        $type = Catalog::productTypes()->create(new CreateProductType('mugs', $ru('Кружки')));
        $product = Catalog::products()->create(new CreateProduct($type->id, 'cup', $ru('Кружка')));
        $variant = Catalog::variants()->create(new CreateVariant($product->id, config('storefront.sku'), weightGrams: 400));
        Catalog::listings()->publish(new PublishProduct($product->id, $channel));
        Catalog::routes()->assignCanonical(new AssignCanonicalSlug(
            $channel, $site->locale, config('storefront.slug'), 'product', $product->id->value,
        ));

        $prices = Pricing::priceLists()->create(new CreatePriceList('retail', 'Розница', $rub, [$channel]));
        Pricing::prices()->set(new SetPrice($prices->id, $variant->sellable, Money::ofMinor(129900, $rub)));
        Pricing::taxes()->defineClass(new DefineTaxClass('standard', 'Основной'));
        Pricing::taxes()->defineZone(new DefineTaxZone('ru', 'Россия', [new TaxZoneMember('RU')]));
        Pricing::taxes()->setRate(new SetTaxRate('standard', 'ru', 0, 'demo'));

        $zone = Shipping::zones()->create(new CreateZone('ru', 'Россия', [ZoneMember::country('RU')]));
        $point = config('storefront.pickup');
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            $point['provider'], $point['code'], $ru('Пункт 1'),
            new Address('RU', city: 'Тестград', lines: ['Проезд Макетов, 1']),
            DeliveryMode::LocalPickup, openingHours: '10–18',
        ));
        $rate = new ZoneRate($zone->id, $rub, new RateSpec('flat', ['amount' => Money::zero($rub)]), taxIncluded: true);
        $method = Shipping::methods()->create(new CreateMethod(
            'pickup', $ru('Самовывоз'), 'manual', [$channel], [$rate], mode: DeliveryMode::LocalPickup,
        ));

        $location = Inventory::locations()->create(new CreateLocation('msk', 'Склад'))->id;
        Inventory::sources()->assign(new AssignSource($channel, $location, 100));
        $item = Inventory::items()->create(new CreateStockItem($variant->sku))->id;
        Inventory::items()->link(new LinkSellable($variant->sellable, $item, 1));
        Inventory::stock()->receive(new ReceiveStock($item, $location, 1));
        $this->binding->assertTransaction();

        return new DemoRefs($store->id->value, $channel->value, $product->id->value, (string) $variant->sellable,
            $prices->id->value, $item->value, $location->value, $method->id->value, true);
    }
}
