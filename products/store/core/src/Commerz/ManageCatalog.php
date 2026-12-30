<?php

declare(strict_types=1);

namespace FlexStore\Core\Commerz;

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
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Access\CartAccess;
use FlexStore\Core\Data\CatalogChange;
use FlexStore\Core\Data\DemoRefs;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final readonly class ManageCatalog
{
    public function __construct(
        private StoreBinding $binding,
        private Transactions $transactions,
        private SaleTermsGuard $guard,
        private Sellables $sellables,
        private AccessChecker $accessChecker,
    ) {}

    private function authorize(ExecutionContext $context): Principal
    {
        $principal = Auth::guard()->user();
        if (! $principal instanceof Principal || CartAccess::isGuest($principal)) {
            throw new StoreDenied;
        }
        if (! $this->accessChecker->allowed($principal, 'store.catalog', 'manage')) {
            throw new StoreDenied('forbidden', 403);
        }
        $this->binding->assertSite($context);

        return $principal;
    }

    private function store(ExecutionContext $context): DemoRefs
    {
        $this->binding->assertTransaction();
        $refs = $this->binding->resolve($context);
        $this->binding->verify($refs);
        $commerceContext = $refs->context();
        Commerz::channels()->assertActive($commerceContext->channel, $commerceContext->currency);

        return $refs;
    }

    /**
     * @return list<array{alias: string, name: string, sku: string, price: int, onHand: int, available: int, active: bool}>
     */
    public function rows(ExecutionContext $context): array
    {
        $this->authorize($context);

        return $this->transactions->run(function () use ($context): array {
            $this->guard->shared();
            $refs = $this->store($context);
            $commerceContext = $refs->context();
            $links = DB::table('str_catalog_links')->where([
                'installation_id' => $context->installationId,
                'site_id' => $context->scope->scopeId,
                'channel_id' => $refs->channel,
            ])->orderBy('alias')->get()->all();
            if ($links === []) {
                return [];
            }
            $items = [];
            foreach ($links as $link) {
                assert(property_exists($link, 'sellable') && is_string($link->sellable));
                $items[] = SellableRef::fromString($link->sellable);
            }
            $snapshots = $this->sellables->resolveMany($items, $commerceContext);
            $prices = Pricing::prices()->resolveMany(
                array_map(static fn (SellableRef $item): ResolvePrice => new ResolvePrice($item, 1), $items),
                $commerceContext,
            );
            $levelsByItem = $this->loadStockLevelsByItem(new LocationId($refs->location));
            $rows = [];
            foreach ($links as $i => $link) {
                assert(property_exists($link, 'sellable') && is_string($link->sellable));
                assert(property_exists($link, 'item_id') && is_string($link->item_id));
                assert(property_exists($link, 'alias') && is_string($link->alias));
                $item = $snapshots[$link->sellable];
                $level = $levelsByItem[$link->item_id] ?? null;
                $rows[] = [
                    'alias' => $link->alias,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'price' => $prices[$i]->unit->amountMinor,
                    'onHand' => $level !== null ? $level->onHand : 0,
                    'available' => $level !== null ? $level->available : 0,
                    'active' => $item->purchasable,
                ];
            }

            return $rows;
        });
    }

    /** @return array<string, StockLevelView> */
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
     * Admission, replay marker, and every mutation share the Commerz transaction under exclusive SaleTermsGuard.
     *
     * @param  Closure(): array<string, mixed>  $payload
     * @return array{CatalogChange, bool}
     */
    public function submit(ExecutionContext $context, Closure $payload): array
    {
        $this->authorize($context);

        return $this->transactions->run(function () use ($context, $payload): array {
            $this->guard->exclusive();
            $principal = $this->authorize($context);
            $refs = $this->store($context);
            $change = CatalogChange::from($payload());
            $scopeKey = [
                'installation_id' => $context->installationId,
                'site_id' => $context->scope->scopeId,
                'channel_id' => $refs->channel,
            ];
            $key = $scopeKey + ['subject_id' => $principal->principalId(), 'request_id' => $change->key];
            $digest = Fingerprint::of([$change->action, $change->fields]);
            $saved = DB::table('str_catalog_requests')->where($key)->value('fingerprint');
            if ($saved !== null) {
                if (! is_string($saved) || ! hash_equals($saved, $digest)) {
                    throw new StoreDenied('idempotency_conflict', 409);
                }

                return [$change, true];
            }
            if ($change->action === 'create') {
                $this->create($context, $refs, $scopeKey, $change->fields);
            } else {
                $this->update($refs, $scopeKey, $change);
            }
            $this->binding->assertTransaction();
            DB::table('str_catalog_requests')->insert($key + ['fingerprint' => $digest]);

            return [$change, false];
        });
    }

    /**
     * @param  array<string, string>  $scopeKey
     * @param  array<string, string>  $data
     */
    private function create(ExecutionContext $context, DemoRefs $refs, array $scopeKey, array $data): void
    {
        $slug = 'shop/'.$data['handle'];
        $this->binding->assertFreePath($context, $slug);
        $channel = $refs->context()->channel;
        $label = static fn (string $text): LocalizedText => LocalizedText::of($context->locale, $text);
        try {
            $type = Catalog::productTypes()->findByCode('store-pair');
        } catch (ProductTypeNotFound) {
            Catalog::options()->define(new DefineOption('store-option', $label('Вариант'), ['a' => $label('A'), 'b' => $label('B')]));
            $type = Catalog::productTypes()->create(new CreateProductType('store-pair', $label('Два варианта'), variantAxes: ['store-option']));
        }
        $product = Catalog::products()->create(new CreateProduct($type->id, $data['handle'], $label($data['name'])));
        Catalog::routes()->assignCanonical(new AssignCanonicalSlug($channel, $context->locale, $slug, 'product', $product->id->value));
        foreach (['a', 'b'] as $code) {
            $variant = Catalog::variants()->create(new CreateVariant($product->id, $data['sku_'.$code], ['store-option' => $code], weightGrams: 400));
            $item = Inventory::items()->create(new CreateStockItem($variant->sku))->id;
            Inventory::items()->link(new LinkSellable($variant->sellable, $item, 1));
            $this->priceAndReceive($refs, $variant->sellable, $item, (int) $data['price_'.$code], (int) $data['stock_'.$code]);
            DB::table('str_catalog_links')->insert($scopeKey + [
                'alias' => $data['handle'].'-'.$code,
                'sellable' => (string) $variant->sellable,
                'item_id' => $item->value,
            ]);
        }
        Catalog::listings()->publish(new PublishProduct($product->id, $channel));
    }

    /** @param array<string, string> $scopeKey */
    private function update(DemoRefs $refs, array $scopeKey, CatalogChange $change): void
    {
        $data = $change->fields;
        $row = DB::table('str_catalog_links')->where($scopeKey + ['alias' => $data['alias']])->first();
        if ($row === null || ! property_exists($row, 'sellable') || ! is_string($row->sellable)
            || ! property_exists($row, 'item_id') || ! is_string($row->item_id)) {
            throw new StoreDenied('unknown_alias', 404);
        }
        $ref = SellableRef::fromString($row->sellable);
        $variant = Catalog::variants()->find(new VariantId($ref->id));
        $commerceContext = $refs->context();
        if (! $variant->sellable->equals($ref) || $variant->status !== VariantStatus::Active
            || ! Catalog::listings()->find($variant->product, $commerceContext->channel)->isAvailableAt($commerceContext->at)) {
            throw new StoreDenied('unavailable', 409);
        }
        if ($change->action === 'withdraw') {
            Catalog::variants()->archive(new ArchiveVariant($variant->id));

            return;
        }
        $item = new StockItemId($row->item_id);
        if (Inventory::items()->links(new ListLinks($ref, $item))->items === []) {
            throw new StoreDenied('binding_conflict', 409);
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
