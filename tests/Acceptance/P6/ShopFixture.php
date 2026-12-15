<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Options\Data\DefineOption;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\Context\CommerceContext;
use Commerz\Facades\Commerz;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\CreateLocation;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Sources\Data\AssignSource;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Pricing\Taxes\Data\DefineTaxClass;
use Commerz\Pricing\Taxes\Data\DefineTaxZone;
use Commerz\Pricing\Taxes\Data\SetTaxRate;
use Commerz\Pricing\Taxes\Data\TaxZoneMember;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Facades\Sales;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\MethodId;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use Commerz\Stores\Data\StoreId;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Builds an isolated, committed Commerz store fixture through public package facades,
 * modeled after Commerz ShopWorld with physical SKU MUG-01 (400 g, stock 1, 1299.00 RUB, 0 bp demo tax).
 */
final class ShopFixture
{
    public const string CURRENCY = 'RUB';
    public const string LOCALE = 'ru';
    public const int UNIT_PRICE_MINOR = 129900;
    public const string LOCAL_PICKUP_METHOD = 'pickup';
    public const string PICKUP_POINT_METHOD = 'pudo';
    public const string COURIER_METHOD = 'courier';
    public const string POINT_PROVIDER = 'local';
    public const string LOCAL_POINT_CODE = 'p1';
    public const string PUDO_POINT_CODE = 'p2';

    private static ?Application $bootedApp = null;

    public function __construct(
        public readonly StoreId $storeId,
        public readonly ChannelId $channelId,
        public readonly SellableRef $mugV1,
        public readonly SellableRef $mugV2,
        public readonly StockItemId $mugV1Item,
        public readonly StockItemId $mugV2Item,
        public readonly LocationId $locationId,
        public readonly MethodId $localPickupMethodId,
        public readonly MethodId $pickupPointMethodId,
        public readonly MethodId $courierMethodId,
    ) {}

    /**
     * Boots the Laravel Store application once per PHP process in testing/pgsql mode.
     */
    public static function bootApplication(): Application
    {
        if (self::$bootedApp instanceof Application) {
            return self::$bootedApp;
        }

        $root = getcwd();
        if (! is_string($root) || ! is_file($root . '/bootstrap/app.php')) {
            throw new RuntimeException('Store application root with bootstrap/app.php is required in cwd.');
        }

        require_once $root . '/vendor/autoload.php';
        $app = require $root . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new RuntimeException('P6 requires APP_ENV=testing and a PostgreSQL connection.');
        }

        self::$bootedApp = $app;

        return $app;
    }

    /**
     * Truncates all Commerz data tables (preserving schema state and migrations) and resets order sequence.
     */
    public static function resetDatabase(): void
    {
        $rows = DB::select(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename LIKE 'cmz\\_%' ESCAPE '\\' AND tablename <> 'cmz_schema_state' ORDER BY tablename",
        );

        $tables = array_map(static fn (object $row): string => (string) $row->tablename, $rows);
        if ($tables !== []) {
            DB::statement('TRUNCATE TABLE ' . implode(', ', $tables) . ' RESTART IDENTITY CASCADE');
        }

        DB::statement('ALTER SEQUENCE IF EXISTS cmz_order_number_seq RESTART WITH 1');
    }

    /**
     * Commits the complete shop fixture before any buyer or parallel worker connections start.
     */
    public static function build(): self
    {
        $rub = Currency::of(self::CURRENCY);
        $ru = static fn (string $text): LocalizedText => LocalizedText::of(self::LOCALE, $text);

        $store = Commerz::stores()->create(new CreateStore('shop1', 'Shop 1', $rub));
        $channel = Commerz::channels()->create(new CreateChannel(
            $store->id,
            'retail',
            'Retail',
            [$rub],
            [self::LOCALE],
            pricesIncludeTax: true,
        ))->id;

        Catalog::options()->define(new DefineOption('variant', $ru('Вариант'), ['v1' => $ru('v1'), 'v2' => $ru('v2')]));
        $type = Catalog::productTypes()->create(new CreateProductType('mugs', $ru('Кружки'), variantAxes: ['variant']));
        $product = Catalog::products()->create(new CreateProduct($type->id, 'mug', $ru('Кружка')));
        $mugV1 = Catalog::variants()->create(new CreateVariant($product->id, 'MUG-01', ['variant' => 'v1'], weightGrams: 400));
        $mugV2 = Catalog::variants()->create(new CreateVariant($product->id, 'MUG-02', ['variant' => 'v2'], weightGrams: 400));
        Catalog::listings()->publish(new PublishProduct($product->id, $channel));

        $location = Inventory::locations()->create(new CreateLocation('msk', 'Moscow'))->id;
        Inventory::sources()->assign(new AssignSource($channel, $location, 100));

        $item1 = Inventory::items()->create(new CreateStockItem('MUG-01'))->id;
        Inventory::items()->link(new LinkSellable($mugV1->sellable, $item1, 1));
        Inventory::stock()->receive(new ReceiveStock($item1, $location, 1));

        $item2 = Inventory::items()->create(new CreateStockItem('MUG-02'))->id;
        Inventory::items()->link(new LinkSellable($mugV2->sellable, $item2, 1));
        Inventory::stock()->receive(new ReceiveStock($item2, $location, 1));

        $level = Inventory::stock()->level($item1, $location);
        if ($level->onHand !== 1 || $level->reserved !== 0 || $level->available !== 1) {
            throw new RuntimeException("Unexpected initial stock triple: {$level->onHand}/{$level->reserved}/{$level->available}");
        }

        $priceList = Pricing::priceLists()->create(new CreatePriceList('retail', 'Retail', $rub, [$channel]));
        Pricing::prices()->set(new SetPrice($priceList->id, $mugV1->sellable, Money::of('1299.00', self::CURRENCY)));
        Pricing::prices()->set(new SetPrice($priceList->id, $mugV2->sellable, Money::of('1299.00', self::CURRENCY)));

        Pricing::taxes()->defineClass(new DefineTaxClass('standard', 'Standard'));
        Pricing::taxes()->defineZone(new DefineTaxZone('ru', 'Russia', [new TaxZoneMember('RU')]));
        Pricing::taxes()->setRate(new SetTaxRate('standard', 'ru', 0, 'demo'));

        $zone = Shipping::zones()->create(new CreateZone('ru', 'Russia', [ZoneMember::country('RU')]));

        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            self::POINT_PROVIDER,
            self::LOCAL_POINT_CODE,
            $ru('Пункт 1'),
            self::pointAddress('Проезд Макетов, 1'),
            \Commerz\Ports\Delivery\Enums\DeliveryMode::LocalPickup,
            openingHours: '10–18',
        ));

        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            self::POINT_PROVIDER,
            self::PUDO_POINT_CODE,
            $ru('Пункт 2'),
            self::pointAddress('Проезд Макетов, 2'),
            \Commerz\Ports\Delivery\Enums\DeliveryMode::PickupPoint,
            openingHours: '10–18',
        ));

        $zeroRate = [
            new ZoneRate($zone->id, $rub, new RateSpec('flat', ['amount' => Money::of('0.00', self::CURRENCY)]), taxIncluded: true),
        ];

        $localMethod = Shipping::methods()->create(new CreateMethod(
            self::LOCAL_PICKUP_METHOD,
            $ru('Самовывоз'),
            'manual',
            [$channel],
            $zeroRate,
            mode: \Commerz\Ports\Delivery\Enums\DeliveryMode::LocalPickup,
        ));

        $pudoMethod = Shipping::methods()->create(new CreateMethod(
            self::PICKUP_POINT_METHOD,
            $ru('Пункт выдачи'),
            'manual',
            [$channel],
            $zeroRate,
            mode: \Commerz\Ports\Delivery\Enums\DeliveryMode::PickupPoint,
        ));

        $courierMethod = Shipping::methods()->create(new CreateMethod(
            self::COURIER_METHOD,
            $ru('Курьер'),
            'manual',
            [$channel],
            $zeroRate,
            mode: \Commerz\Ports\Delivery\Enums\DeliveryMode::Shipping,
        ));

        return new self(
            $store->id,
            $channel,
            $mugV1->sellable,
            $mugV2->sellable,
            $item1,
            $item2,
            $location,
            $localMethod->id,
            $pudoMethod->id,
            $courierMethod->id,
        );
    }

    public function context(): CommerceContext
    {
        return CommerceContext::for($this->channelId, Currency::of(self::CURRENCY), self::LOCALE);
    }

    public static function pointAddress(string $streetLine = 'Проезд Макетов, 1'): \Commerz\Ports\Delivery\Data\Address
    {
        return new \Commerz\Ports\Delivery\Data\Address('RU', city: 'Тестград', lines: [$streetLine]);
    }

    public static function syntheticBuyerAddress(): \Commerz\Ports\Delivery\Data\Address
    {
        return new \Commerz\Ports\Delivery\Data\Address(
            'RU',
            city: 'Тестград',
            postalCode: '101000',
            lines: ['ул. Синтетическая, 10'],
            recipient: 'Тестовый Покупатель',
            phone: '+79000000000',
        );
    }

    public function createCartWithItem(SellableRef $sellable, int $quantity = 1): CartView
    {
        $cart = Sales::carts()->create(new CreateCart($this->context()));

        return Sales::carts()->addLine(new AddCartLine($cart->id, $sellable, $quantity));
    }

    public function selectLocalPickup(CartId $cartId, string $provider = self::POINT_PROVIDER, string $code = self::LOCAL_POINT_CODE, string $street = 'Проезд Макетов, 1'): CartView
    {
        $point = new \Commerz\Ports\Delivery\Data\PickupPointDestination(
            $code,
            $provider,
            \Commerz\Ports\Delivery\Enums\DeliveryMode::LocalPickup,
            self::pointAddress($street),
            name: 'Пункт 1',
        );

        return Sales::carts()->selectDelivery(new SelectDelivery(
            $cartId,
            self::LOCAL_PICKUP_METHOD,
            \Commerz\Ports\Delivery\Enums\DeliveryMode::LocalPickup,
            $point,
        ));
    }

    public function selectPickupPoint(CartId $cartId, string $provider = self::POINT_PROVIDER, string $code = self::PUDO_POINT_CODE, string $street = 'Проезд Макетов, 2'): CartView
    {
        $point = new \Commerz\Ports\Delivery\Data\PickupPointDestination(
            $code,
            $provider,
            \Commerz\Ports\Delivery\Enums\DeliveryMode::PickupPoint,
            self::pointAddress($street),
            name: 'Пункт 2',
        );

        return Sales::carts()->selectDelivery(new SelectDelivery(
            $cartId,
            self::PICKUP_POINT_METHOD,
            \Commerz\Ports\Delivery\Enums\DeliveryMode::PickupPoint,
            $point,
        ));
    }

    public function selectCourierWithSyntheticAddress(CartId $cartId): CartView
    {
        Sales::carts()->setAddress(new SetCartAddress($cartId, AddressRole::Shipping, self::syntheticBuyerAddress()));

        return Sales::carts()->selectDelivery(new SelectDelivery(
            $cartId,
            self::COURIER_METHOD,
            \Commerz\Ports\Delivery\Enums\DeliveryMode::Shipping,
        ));
    }
}
