<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Contracts;

/**
 * Commerce-agnostic port for writing imported catalog entities (categories, products, variants, prices, stock).
 *
 * Implementations live in optional commerce bridges (e.g. `products/store/cms-bridge`) so `packages/migrate`
 * remains strictly isolated from `Commerz\*` and `FlexStore\*` in CMS-only editions.
 */
interface CatalogProductSink
{
    public function ensureProductType(string $code, string $locale, string $label): string;

    public function createCategory(string $handle, string $locale, string $name, ?string $parentCategoryId): string;

    /**
     * @param  list<string>  $categoryIds
     */
    public function createProduct(
        string $productTypeId,
        string $handle,
        string $locale,
        string $name,
        ?string $description,
        array $categoryIds,
        string $channelId,
    ): string;

    /**
     * @return array{sellableRef: string, stockItemId: string}
     */
    public function createVariantWithStockItem(string $productId, string $sku): array;

    public function setPrice(string $priceListId, string $sellableRef, int $amountMinor, string $currencyCode): void;

    public function receiveStock(string $stockItemId, string $locationId, int $quantity): void;
}
