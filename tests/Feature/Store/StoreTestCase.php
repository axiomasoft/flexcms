<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use Commerz\Catalog\CatalogServiceProvider;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\CommerzServiceProvider;
use Commerz\Context\CommerceContext;
use Commerz\Facades\Commerz;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\InventoryServiceProvider;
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
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Pricing\PricingServiceProvider;
use Commerz\Pricing\Taxes\Data\DefineTaxClass;
use Commerz\Pricing\Taxes\Data\DefineTaxZone;
use Commerz\Pricing\Taxes\Data\SetTaxRate;
use Commerz\Pricing\Taxes\Data\TaxZoneMember;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Checkout\Data\OfferView;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\SalesServiceProvider;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\MethodId;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\ShippingServiceProvider;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use Commerz\Stores\Data\StoreId;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexStore\Core\Data\DemoRefs;
use FlexStore\Core\StoreCoreServiceProvider;
use FlexStore\Core\Support\StrictJson;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store as SessionStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

/**
 * Isolated PG 17 test harness booting ONLY Commerz + FlexStore\Core (ZERO FlexCMS\* providers).
 */
abstract class StoreTestCase extends TestCase
{
    public const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    public const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    public const string SITE_ID = '01950000-0000-7000-8000-000000000100';

    public const string RESTORE_EPOCH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected const string CURRENCY = 'RUB';

    protected const string LOCALE = 'ru';

    protected const int UNIT_PRICE_MINOR = 129900;

    protected const string SKU_V1 = 'MUG-01';

    protected const string SKU_V2 = 'MUG-02';

    protected string $schemaName = '';

    protected ?Application $appInstance = null;

    protected ?Container $previousContainer = null;

    protected ?ExecutionContext $ctx = null;

    protected ?StoreId $storeId = null;

    protected ?ChannelId $channelId = null;

    protected ?PriceListId $priceListId = null;

    protected ?LocationId $locationId = null;

    protected ?SellableRef $mugV1 = null;

    protected ?SellableRef $mugV2 = null;

    protected ?StockItemId $mugV1Item = null;

    protected ?MethodId $pickupMethodId = null;

    protected ?DemoRefs $demoRefs = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p10_str_'.bin2hex(random_bytes(4));

        $app = $this->createStandaloneStoreApp($this->schemaName);
        $this->appInstance = $app;
        $this->activateApp($app);

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm SCHEMA public');
        DB::statement("CREATE SCHEMA {$this->schemaName}");
        DB::statement("SET search_path TO {$this->schemaName}, public");

        $this->runMigrations($app);
        $this->seedPhysicalProduct();
    }

    protected function tearDown(): void
    {
        if ($this->appInstance instanceof Application && $this->schemaName !== '') {
            $this->activateApp($this->appInstance);
            try {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                DB::statement('SET search_path TO public');
                DB::statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            } catch (\Throwable) {
                // Best-effort cleanup of ephemeral schema.
            }
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    protected function createStandaloneStoreApp(string $schema): Application
    {
        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        $pg = TestEnvironment::pgConnectionConfig('app');
        $pg['search_path'] = $schema;

        $app->singleton('config', static fn (): Repository => new Repository([
            'app' => [
                'env' => 'testing',
                'debug' => true,
                'locale' => self::LOCALE,
                'fallback_locale' => self::LOCALE,
                'key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            ],
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => $pg,
                ],
                'migrations' => 'migrations',
            ],
            'cache' => [
                'default' => 'array',
                'stores' => [
                    'array' => ['driver' => 'array', 'serialize' => false],
                ],
            ],
            'commerz' => [
                'connection' => 'pgsql',
                'table_prefix' => 'cmz_',
                'stock' => 'inventory',
            ],
            'commerz-sales' => [
                'checkout' => [
                    'require_delivery' => true,
                    'multi_seller_split' => false,
                ],
                'orders' => [
                    'payment_due_minutes' => null,
                ],
            ],
            'store' => [
                'testMode' => true,
                'sandbox_mode' => true,
                'salesOpen' => true,
                'store' => 'shop1',
                'seller' => 'seller1',
                'channel' => 'retail',
                'currency' => self::CURRENCY,
                'locale' => self::LOCALE,
                'default_locale' => self::LOCALE,
                'sku' => self::SKU_V1,
                'slug' => 'shop/cup',
                'pickup' => ['provider' => 'local', 'code' => 'p1'],
                'installation' => [
                    'installation_id' => self::INSTALL_ID,
                    'restore_epoch' => self::RESTORE_EPOCH,
                ],
            ],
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
        $this->activateApp($app);
        $app->boot();

        return $app;
    }

    protected function activateApp(Application $app): void
    {
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    private function runMigrations(Application $app): void
    {
        $root = dirname(__DIR__, 3);
        $paths = [
            $root.'/extra/vendors/commerz/packages/core/database/migrations',
            $root.'/extra/vendors/commerz/packages/catalog/database/migrations',
            $root.'/extra/vendors/commerz/packages/pricing/database/migrations',
            $root.'/extra/vendors/commerz/packages/inventory/database/migrations',
            $root.'/extra/vendors/commerz/packages/shipping/database/migrations',
            $root.'/extra/vendors/commerz/packages/sales/database/migrations',
            $root.'/products/store/core/database/migrations',
        ];

        $migrator = new Migrator(
            new DatabaseMigrationRepository($app->make('db'), 'migrations'),
            $app->make('db'),
            new Filesystem,
            $app->make('events'),
        );
        $migrator->getRepository()->createRepository();
        $migrator->run($paths);
    }

    private function seedPhysicalProduct(int $initialStock = 1): void
    {
        $app = $this->app();
        $rub = Currency::of(self::CURRENCY);
        $ru = static fn (string $text): LocalizedText => LocalizedText::of(self::LOCALE, $text);

        $store = Commerz::stores()->create(new CreateStore('shop1', 'Магазин', $rub));
        $channel = Commerz::channels()->create(new CreateChannel(
            $store->id,
            'retail',
            'Розница',
            [$rub],
            [self::LOCALE],
            pricesIncludeTax: true,
        ));
        $type = Catalog::productTypes()->create(new CreateProductType('mugs', $ru('Кружки')));
        $product1 = Catalog::products()->create(new CreateProduct($type->id, 'cup-v1', $ru('Кружка V1')));
        $product2 = Catalog::products()->create(new CreateProduct($type->id, 'cup-v2', $ru('Кружка V2')));
        $v1 = Catalog::variants()->create(new CreateVariant($product1->id, self::SKU_V1, weightGrams: 400));
        $v2 = Catalog::variants()->create(new CreateVariant($product2->id, self::SKU_V2, weightGrams: 400));
        Catalog::listings()->publish(new PublishProduct($product1->id, $channel->id));
        Catalog::listings()->publish(new PublishProduct($product2->id, $channel->id));

        $priceList = Pricing::priceLists()->create(new CreatePriceList('retail', 'Розница', $rub, [$channel->id]));
        Pricing::prices()->set(new SetPrice($priceList->id, $v1->sellable, Money::ofMinor(self::UNIT_PRICE_MINOR, $rub)));
        Pricing::prices()->set(new SetPrice($priceList->id, $v2->sellable, Money::ofMinor(self::UNIT_PRICE_MINOR, $rub)));
        Pricing::taxes()->defineClass(new DefineTaxClass('standard', 'Основной'));
        Pricing::taxes()->defineZone(new DefineTaxZone('ru', 'Россия', [new TaxZoneMember('RU')]));
        Pricing::taxes()->setRate(new SetTaxRate('standard', 'ru', 0, 'demo'));

        $zone = Shipping::zones()->create(new CreateZone('ru', 'Россия', [ZoneMember::country('RU')]));
        // Twin points: identical address & rate, distinct pickupPointId!
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            'local',
            'p1',
            $ru('Пункт выдачи'),
            new Address('RU', city: 'Тестград', lines: ['ул. Примерная, д. 1']),
            DeliveryMode::LocalPickup,
            openingHours: '10–18',
        ));
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
            'local',
            'p2',
            $ru('Пункт выдачи'),
            new Address('RU', city: 'Тестград', lines: ['ул. Примерная, д. 1']),
            DeliveryMode::LocalPickup,
            openingHours: '10–18',
        ));
        $rate = new ZoneRate($zone->id, $rub, new RateSpec('flat', ['amount' => Money::zero($rub)]), taxIncluded: true);
        $method = Shipping::methods()->create(new CreateMethod(
            'pickup',
            $ru('Самовывоз'),
            'manual',
            [$channel->id],
            [$rate],
            mode: DeliveryMode::LocalPickup,
        ));

        $location = Inventory::locations()->create(new CreateLocation('msk', 'Склад'));
        Inventory::sources()->assign(new AssignSource($channel->id, $location->id, 100));
        $item1 = Inventory::items()->create(new CreateStockItem($v1->sku));
        $item2 = Inventory::items()->create(new CreateStockItem($v2->sku));
        Inventory::items()->link(new LinkSellable($v1->sellable, $item1->id, 1));
        Inventory::items()->link(new LinkSellable($v2->sellable, $item2->id, 1));
        Inventory::stock()->receive(new ReceiveStock($item1->id, $location->id, $initialStock));
        Inventory::stock()->receive(new ReceiveStock($item2->id, $location->id, $initialStock));

        $this->storeId = $store->id;
        $this->channelId = $channel->id;
        $this->priceListId = $priceList->id;
        $this->locationId = $location->id;
        $this->mugV1 = $v1->sellable;
        $this->mugV2 = $v2->sellable;
        $this->mugV1Item = $item1->id;
        $this->pickupMethodId = $method->id;
        $this->demoRefs = new DemoRefs(
            store: $store->id->value,
            channel: $channel->id->value,
            product: $product1->id->value,
            v1: (string) $v1->sellable,
            priceList: $priceList->id->value,
            item: $item1->id->value,
            location: $location->id->value,
            method: $method->id->value,
            testMode: true,
        );

        $this->ctx = new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', self::SITE_ID),
            locale: self::LOCALE,
            channel: 'retail',
            restoreEpoch: self::RESTORE_EPOCH,
            appId: '01950000-0000-7000-8000-000000000002',
        );

        $app->instance(ExecutionContext::class, $this->ctx);
        $app['config']->set('store.refs.'.self::SITE_ID, get_object_vars($this->demoRefs));

        $session = new SessionStore('testing', new ArraySessionHandler(120));
        $session->start();
        $session->put('store.guest', bin2hex(random_bytes(32)));
        $request = Request::create('/shop', 'GET');
        $request->setLaravelSession($session);
        $app->instance('request', $request);

        DB::table('str_catalog_links')->insert([
            'installation_id' => self::INSTALL_ID,
            'site_id' => self::SITE_ID,
            'channel_id' => $channel->id->value,
            'alias' => 'v2',
            'sellable' => (string) $v2->sellable,
            'item_id' => $item2->id->value,
        ]);
    }

    protected function app(): Application
    {
        return $this->appInstance ?? throw new \LogicException('Store app not booted.');
    }

    protected function context(): ExecutionContext
    {
        return $this->ctx ?? throw new \LogicException('ExecutionContext not initialized.');
    }

    protected function refs(): DemoRefs
    {
        return $this->demoRefs ?? throw new \LogicException('DemoRefs not initialized.');
    }

    protected function channelId(): ChannelId
    {
        return $this->channelId ?? throw new \LogicException('ChannelId not initialized.');
    }

    protected function commerceContext(): CommerceContext
    {
        return CommerceContext::for($this->channelId(), Currency::of(self::CURRENCY), self::LOCALE);
    }

    /**
     * Creates a cart (v1), adds physical mug (v2), selects LocalPickup (v3), and returns CartView at version 3.
     */
    protected function preparePhysicalPickupCart(string $pointCode = 'p1', ?SellableRef $sellable = null): CartView
    {
        $cart = Sales::carts()->create(new CreateCart($this->commerceContext()));
        $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $sellable ?? ($this->mugV1 ?? throw new \LogicException), 1));
        $cart = Sales::carts()->selectDelivery(new SelectDelivery(
            cart: $cart->id,
            methodCode: 'pickup',
            mode: DeliveryMode::LocalPickup,
            pickupPoint: new PickupPointDestination(
                pointId: $pointCode,
                provider: 'local',
                mode: DeliveryMode::LocalPickup,
                address: new Address('RU', city: 'Тестград', lines: ['ул. Примерная, д. 1']),
                name: 'Пункт выдачи',
            ),
        ));

        $this->bindCartAccess($cart->id);

        return $cart;
    }

    protected function bindCartAccess(CartId $cartId): void
    {
        $guest = (string) $this->app()->make('request')->session()->get('store.guest');
        DB::table('str_cart_access')->insert([
            'installation_id' => self::INSTALL_ID,
            'site_id' => self::SITE_ID,
            'cart_id' => $cartId->value,
            'subject_hash' => hash('sha256', $guest),
            'restore_epoch' => self::RESTORE_EPOCH,
            'generation' => 1,
        ]);
    }

    protected function guestSubjectHash(): string
    {
        $guest = (string) $this->app()->make('request')->session()->get('store.guest');

        return hash('sha256', $guest);
    }

    /** @param array<string, string>|null $aliases */
    protected function quoteCart(CartView $cart, ?array $aliases = null): OfferView
    {
        $map = $aliases ?? [
            (string) $this->mugV1 => 'v1',
            (string) $this->mugV2 => 'v2',
        ];

        return Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id,
            expectedVersion: $cart->version,
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $this->guestSubjectHash(),
            testMode: true,
            ttlSeconds: 900,
            aliases: $map,
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
    }

    /** @return array<string, mixed> */
    protected function loadGoldenVector(): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/store-checkout-and-outbox.json');

        return StrictJson::decodeObject($raw, 65536, 12);
    }

    protected function setStockForV1(int $targetStock): void
    {
        $item = $this->mugV1Item ?? throw new \LogicException;
        $location = $this->locationId ?? throw new \LogicException;
        $level = Inventory::stock()->level($item, $location);
        $delta = $targetStock - $level->onHand;
        if ($delta > 0) {
            Inventory::stock()->receive(new ReceiveStock($item, $location, $delta));
        }
    }

    protected function newUuid(): string
    {
        return (string) Str::uuid();
    }
}
