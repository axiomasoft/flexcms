<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commerz;

use Closure;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Options\Data\DefineOption;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\ProductTypes\Exceptions\ProductTypeNotFound;
use Commerz\Catalog\Routes\Data\AssignCanonicalSlug;
use Commerz\Catalog\Variants\Data\ArchiveVariant;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\Catalog\Variants\Data\VariantId;
use Commerz\Catalog\Variants\Enums\VariantStatus;
use Commerz\Facades\Commerz;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Items\Data\ListLinks;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ListStockLevels;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Inventory\Stock\Data\StockLevelView;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Money;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Operations\Fingerprint;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Pricing\Prices\Data\SetPrice;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Data\CatalogChange;
use FlexStore\Storefront\Data\DemoRefs;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final readonly class ManageCatalog
{
    public function __construct(
        private StoreBinding $binding,
        private Transactions $transactions,
        private SaleTermsGuard $guard,
        private Sellables $sellables,
    ) {}

    private function authorize(SiteScope $site): SiteUser
    {
        if (! app(SiteDataContext::class)->has() || ! app()->bound(Viewer::class)) {
            throw new Denied;
        }
        app(Authorize::class)->handle($site, app(Viewer::class), new ActionRequest('catalog', 'manage', []))->enforce();
        $user = self::siteUser(Auth::guard()->user());
        if (! $user instanceof SiteUser) {
            throw new Denied;
        }
        app(SiteUserProvider::class)->member($site, $user->principalId(), $user->version);

        return $user;
    }

    private static function siteUser(?object $user): ?SiteUser
    {
        return $user instanceof SiteUser ? $user : null;
    }

    private function store(SiteScope $site): DemoRefs
    {
        $this->binding->assertTransaction();
        $refs = $this->binding->resolve($site);
        $this->binding->verify($refs);
        $context = $refs->context();
        Commerz::channels()->assertActive($context->channel, $context->currency);

        return $refs;
    }

    /**
     * @return list<array{alias: string, name: string, sku: string, price: int, onHand: int, available: int, active: bool}>
     */
    public function rows(SiteScope $site): array
    {
        $this->authorize($site);

        return $this->transactions->run(function () use ($site): array {
            $this->guard->shared();
            $refs = $this->store($site);
            $context = $refs->context();
            $links = DB::table('str_catalog_links')->where($site->key()->columns() + ['channel_id' => $refs->channel])
                ->orderBy('alias')->get()->all();
            if ($links === []) {
                return [];
            }
            $items = [];
            foreach ($links as $link) {
                assert(property_exists($link, 'sellable') && is_string($link->sellable));
                $items[] = SellableRef::fromString($link->sellable);
            }
            $snapshots = $this->sellables->resolveMany($items, $context);
            $prices = Pricing::prices()->resolveMany(
                array_map(static fn (SellableRef $item): ResolvePrice => new ResolvePrice($item, 1), $items),
                $context,
            );
            $levelsByItem = $this->loadStockLevelsByItem(new LocationId($refs->location));
            $rows = [];
            foreach ($links as $i => $link) {
                assert(property_exists($link, 'sellable') && is_string($link->sellable));
                assert(property_exists($link, 'item_id') && is_string($link->item_id));
                assert(property_exists($link, 'alias') && is_string($link->alias));
                $item = $snapshots[$link->sellable];
                $level = $levelsByItem[$link->item_id] ?? null;
                $rows[] = ['alias' => $link->alias, 'name' => $item->name, 'sku' => $item->sku,
                    'price' => $prices[$i]->unit->amountMinor, 'onHand' => $level !== null ? $level->onHand : 0,
                    'available' => $level !== null ? $level->available : 0, 'active' => $item->purchasable];
            }

            return $rows;
        });
    }

    /**
     * Batch-loads all stock levels for a location in paginated queries (500/page)
     * instead of issuing one Inventory::stock()->level() query per SKU.
     *
     * @return array<string, StockLevelView>
     */
    private function loadStockLevelsByItem(LocationId $location): array
    {
        $byItem = [];
        $cursor = null;
        do {
            $page = Inventory::stock()->list(new ListStockLevels(location: $location, first: 500, after: $cursor));
            foreach ($page->items as $level) {
                $byItem[$level->item->value] = $level;
            }
            $cursor = $page->next;
        } while ($cursor !== null);

        return $byItem;
    }

    /**
     * Admission, the replay marker and every owner mutation share the Commerz transaction.
     *
     * @param  Closure(): array<string, mixed>  $payload
     * @return array{CatalogChange, bool}
     */
    public function submit(SiteScope $site, Closure $payload): array
    {
        $this->authorize($site);
        $scope = app(SiteDataContext::class)->current();

        return $this->transactions->run(fn (): array => app(WorkScopeRunner::class)->run($scope, function () use ($site, $scope, $payload): array {
            app(CurrentWorkScope::class)->assert($scope, DB::connection());
            $this->guard->exclusive();
            $user = $this->authorize($site);
            $refs = $this->store($site);
            $change = CatalogChange::from($payload());
            $scopeKey = $site->key()->columns() + ['channel_id' => $refs->channel];
            $key = $scopeKey + ['subject_id' => $user->principalId(), 'request_id' => $change->key];
            $digest = Fingerprint::of([$change->action, $change->fields]);
            $saved = DB::table('str_catalog_requests')->where($key)->value('fingerprint');
            if ($saved !== null) {
                if (! is_string($saved) || ! hash_equals($saved, $digest)) {
                    throw new Denied('idempotency_conflict', 409);
                }

                return [$change, true];
            }
            if ($change->action === 'create') {
                $this->create($site, $refs, $scopeKey, $change->fields);
            } else {
                $this->update($refs, $scopeKey, $change);
            }
            $this->binding->assertTransaction();
            DB::table('str_catalog_requests')->insert($key + ['fingerprint' => $digest]);

            return [$change, false];
        }));
    }

    /**
     * @param  array<string, string>  $scopeKey
     * @param  array<string, string>  $data
     */
    private function create(SiteScope $site, DemoRefs $refs, array $scopeKey, array $data): void
    {
        $slug = 'shop/'.$data['handle'];
        $this->binding->assertFreePath($site, $slug);
        $channel = $refs->context()->channel;
        $label = static fn (string $text): LocalizedText => LocalizedText::of($site->locale, $text);
        try {
            $type = Catalog::productTypes()->findByCode('store-pair');
        } catch (ProductTypeNotFound) {
            Catalog::options()->define(new DefineOption('store-option', $label('Вариант'), ['a' => $label('A'), 'b' => $label('B')]));
            $type = Catalog::productTypes()->create(new CreateProductType('store-pair', $label('Два варианта'),
                variantAxes: ['store-option']));
        }
        $product = Catalog::products()->create(new CreateProduct($type->id, $data['handle'], $label($data['name'])));
        Catalog::routes()->assignCanonical(new AssignCanonicalSlug($channel, $site->locale, $slug, 'product', $product->id->value));
        foreach (['a', 'b'] as $code) {
            $variant = Catalog::variants()->create(new CreateVariant($product->id, $data['sku_'.$code],
                ['store-option' => $code], weightGrams: 400));
            $item = Inventory::items()->create(new CreateStockItem($variant->sku))->id;
            Inventory::items()->link(new LinkSellable($variant->sellable, $item, 1));
            $this->priceAndReceive($refs, $variant->sellable, $item, (int) $data['price_'.$code], (int) $data['stock_'.$code]);
            DB::table('str_catalog_links')->insert($scopeKey + ['alias' => $data['handle'].'-'.$code,
                'sellable' => (string) $variant->sellable, 'item_id' => $item->value]);
        }
        Catalog::listings()->publish(new PublishProduct($product->id, $channel));
    }

    /**
     * @param  array<string, string>  $scopeKey
     */
    private function update(DemoRefs $refs, array $scopeKey, CatalogChange $change): void
    {
        $data = $change->fields;
        $row = DB::table('str_catalog_links')->where($scopeKey + ['alias' => $data['alias']])->first();
        if ($row === null || ! property_exists($row, 'sellable') || ! is_string($row->sellable)
            || ! property_exists($row, 'item_id') || ! is_string($row->item_id)) {
            throw new Denied('unknown_alias', 404);
        }
        $ref = SellableRef::fromString($row->sellable);
        $variant = Catalog::variants()->find(new VariantId($ref->id));
        $context = $refs->context();
        if (! $variant->sellable->equals($ref) || $variant->status !== VariantStatus::Active
            || ! Catalog::listings()->find($variant->product, $context->channel)->isAvailableAt($context->at)) {
            throw new Denied('unavailable', 409);
        }
        if ($change->action === 'withdraw') {
            Catalog::variants()->archive(new ArchiveVariant($variant->id));

            return;
        }
        $item = new StockItemId($row->item_id);
        if (Inventory::items()->links(new ListLinks($ref, $item))->items === []) {
            throw new Denied('binding_conflict', 409);
        }
        $this->priceAndReceive($refs, $ref, $item, (int) $data['price'], (int) $data['stock']);
    }

    private function priceAndReceive(DemoRefs $refs, SellableRef $ref, StockItemId $item, int $price, int $stock): void
    {
        Pricing::prices()->set(new SetPrice(new PriceListId($refs->priceList), $ref, Money::ofMinor($price, $refs->context()->currency)));
        if ($stock > 0) {
            Inventory::stock()->receive(new ReceiveStock($item, new LocationId($refs->location), $stock));
        }
    }
}
