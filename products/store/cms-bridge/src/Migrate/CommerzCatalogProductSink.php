<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Migrate;

use Commerz\Catalog\Categories\Data\AssignProductCategories;
use Commerz\Catalog\Categories\Data\CategoryId;
use Commerz\Catalog\Categories\Data\CreateCategory;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\ProductTypes\Data\ProductTypeId;
use Commerz\Catalog\ProductTypes\Exceptions\ProductTypeNotFound;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Stores\Data\ChannelId;
use FlexCMS\Migrate\Contracts\CatalogProductSink;

/**
 * Commerz-backed implementation of {@see CatalogProductSink} registered by `flexstore/cms-bridge`.
 */
final readonly class CommerzCatalogProductSink implements CatalogProductSink
{
    public function ensureProductType(string $code, string $locale, string $label): string
    {
        try {
            $productType = Catalog::productTypes()->findByCode($code);
        } catch (ProductTypeNotFound) {
            $productType = Catalog::productTypes()->create(new CreateProductType(
                $code,
                LocalizedText::of($locale, $label),
            ));
        }

        return $productType->id->value;
    }

    public function createCategory(string $handle, string $locale, string $name, ?string $parentCategoryId): string
    {
        $category = Catalog::categories()->create(new CreateCategory(
            $handle,
            LocalizedText::of($locale, $name),
            $parentCategoryId !== null ? new CategoryId($parentCategoryId) : null,
        ));

        return $category->id->value;
    }

    public function createProduct(
        string $productTypeId,
        string $handle,
        string $locale,
        string $name,
        ?string $description,
        array $categoryIds,
        string $channelId,
    ): string {
        $product = Catalog::products()->create(new CreateProduct(
            new ProductTypeId($productTypeId),
            $handle,
            LocalizedText::of($locale, $name),
            $description !== null && $description !== '' ? LocalizedText::of($locale, $description) : null,
        ));

        if ($categoryIds !== []) {
            $refs = array_map(static fn (string $id): CategoryId => new CategoryId($id), $categoryIds);
            Catalog::categories()->assign(new AssignProductCategories($product->id, $refs));
        }

        Catalog::listings()->publish(new PublishProduct($product->id, new ChannelId($channelId)));

        return $product->id->value;
    }

    public function createVariantWithStockItem(string $productId, string $sku): array
    {
        $variant = Catalog::variants()->create(new CreateVariant(
            new ProductId($productId),
            $sku,
        ));

        $itemId = Inventory::items()->create(new CreateStockItem($variant->sku))->id;
        Inventory::items()->link(new LinkSellable($variant->sellable, $itemId, 1));

        return [
            'sellableRef' => (string) $variant->sellable,
            'stockItemId' => $itemId->value,
        ];
    }

    public function setPrice(string $priceListId, string $sellableRef, int $amountMinor, string $currencyCode): void
    {
        Pricing::prices()->set(new SetPrice(
            new PriceListId($priceListId),
            SellableRef::fromString($sellableRef),
            Money::ofMinor($amountMinor, Currency::of($currencyCode)),
        ));
    }

    public function receiveStock(string $stockItemId, string $locationId, int $quantity): void
    {
        Inventory::stock()->receive(new ReceiveStock(
            new StockItemId($stockItemId),
            new LocationId($locationId),
            $quantity,
        ));
    }
}
