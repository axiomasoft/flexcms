<?php

declare(strict_types=1);

namespace Commerz\Catalog\Projection\Internal;

use Commerz\Catalog\Common\Internal\Documents;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\ProductTypes\Enums\AttributeLevel;
use Commerz\Catalog\Projection\Data\StorefrontProductView;
use Commerz\Catalog\Projection\Data\StorefrontVariantView;
use Commerz\Catalog\Variants\Data\VariantId;
use Commerz\Ports\Prices\Data\ResolvedPrice;
use Commerz\Schema\Rows;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\ChannelView;
use Packman\Attributes\Internal;

/**
 * Pure snapshot serializer and row hydrator for `cmz_storefront_products`.
 */
#[Internal]
final readonly class StorefrontSnapshotBuilder
{
    /**
     * @param  list<object>  $variantRows
     * @param  array<string, array<array-key, mixed>>  $variantDocs
     * @param  array<string, AttributeLevel>  $slotLevels
     * @param  list<string>  $overridableCodes
     * @param  array<string, true>  $retired
     * @param  array<string, ResolvedPrice>  $pricesByVariant
     * @param  array<string, bool>  $inStockByVariant
     * @param  array<string, array<string, string>>  $optionsByVariant
     * @param  list<string>  $categories
     * @param  list<string>  $collections
     * @return array{channel_id: string, locale: string, product_id: string, snapshot: string, price_min_minor: int|null, price_max_minor: int|null, in_stock: bool, updated_at: string}
     */
    public static function buildRow(
        object $productRow,
        ChannelView $channel,
        string $locale,
        array $variantRows,
        array $variantDocs,
        array $slotLevels,
        array $overridableCodes,
        array $retired,
        array $pricesByVariant,
        array $inStockByVariant,
        array $optionsByVariant,
        array $categories,
        array $collections,
        string $updatedAt,
    ): array {
        $productId = Rows::string($productRow, 'id');
        $productDoc = Documents::decode(Rows::string($productRow, 'attributes'));
        $productOnlyAttrs = [];

        foreach ($productDoc as $code => $value) {
            $codeStr = (string) $code;
            if (! isset($retired[$codeStr]) && ($slotLevels[$codeStr] ?? AttributeLevel::Product) === AttributeLevel::Product) {
                $productOnlyAttrs[$codeStr] = $value;
            }
        }
        ksort($productOnlyAttrs, SORT_STRING);

        $variantSnapshots = [];
        $minPrice = null;
        $maxPrice = null;
        $anyInStock = false;

        foreach ($variantRows as $variantRow) {
            $vId = Rows::string($variantRow, 'id');
            $effective = $variantDocs[$vId] ?? [];

            foreach ($overridableCodes as $code) {
                if (! array_key_exists($code, $effective) && array_key_exists($code, $productDoc)) {
                    $effective[$code] = $productDoc[$code];
                }
            }

            $effective = array_diff_key($effective, $retired);
            ksort($effective, SORT_STRING);

            $price = $pricesByVariant[$vId] ?? null;
            $vInStock = $inStockByVariant[$vId] ?? false;
            $anyInStock = $anyInStock || $vInStock;

            if ($price instanceof ResolvedPrice) {
                $minor = $price->unit->amountMinor;
                $minPrice = $minPrice === null ? $minor : min($minPrice, $minor);
                $maxPrice = $maxPrice === null ? $minor : max($maxPrice, $minor);
            }

            $variantSnapshots[] = [
                'id' => $vId,
                'sku' => Rows::string($variantRow, 'sku'),
                'options' => $optionsByVariant[$vId] ?? [],
                'effective_attributes' => $effective,
                'price_minor' => $price?->unit->amountMinor,
                'compare_at_minor' => $price?->compareAt?->amountMinor,
                'currency' => $price?->unit->currency->code,
                'tax_included' => $price instanceof ResolvedPrice ? $price->taxIncluded : $channel->pricesIncludeTax,
                'in_stock' => $vInStock,
                'position' => Rows::int($variantRow, 'position'),
            ];
        }

        $localizedDesc = Rows::nullableString($productRow, 'description') === null
            ? null
            : Rows::localized($productRow, 'description');

        $snapshot = [
            'product_id' => $productId,
            'handle' => Rows::string($productRow, 'handle'),
            'name' => Rows::localized($productRow, 'name')->resolve($locale),
            'description' => $localizedDesc?->resolve($locale),
            'kind' => Rows::string($productRow, 'product_kind'),
            'currency' => $channel->defaultCurrency->code,
            'product_attributes' => $productOnlyAttrs,
            'categories' => $categories,
            'collections' => $collections,
            'variants' => $variantSnapshots,
        ];

        return [
            'channel_id' => $channel->id->value,
            'locale' => $locale,
            'product_id' => $productId,
            'snapshot' => Documents::encode($snapshot),
            'price_min_minor' => $minPrice,
            'price_max_minor' => $maxPrice,
            'in_stock' => $anyInStock,
            'updated_at' => $updatedAt,
        ];
    }

    public static function hydrateView(object $row): StorefrontProductView
    {
        $rawSnapshot = Documents::decode(Rows::string($row, 'snapshot'));
        /** @var array<string, mixed> $snapshot */
        $snapshot = [];

        foreach ($rawSnapshot as $k => $v) {
            $snapshot[(string) $k] = $v;
        }

        $productAttrs = [];
        if (isset($snapshot['product_attributes']) && is_array($snapshot['product_attributes'])) {
            foreach ($snapshot['product_attributes'] as $k => $v) {
                $productAttrs[(string) $k] = $v;
            }
        }

        return new StorefrontProductView(
            channel: new ChannelId(Rows::string($row, 'channel_id')),
            locale: Rows::string($row, 'locale'),
            product: new ProductId(Rows::string($row, 'product_id')),
            handle: isset($snapshot['handle']) && is_string($snapshot['handle']) ? $snapshot['handle'] : '',
            name: isset($snapshot['name']) && is_string($snapshot['name']) ? $snapshot['name'] : '',
            description: isset($snapshot['description']) && is_string($snapshot['description']) ? $snapshot['description'] : null,
            kind: isset($snapshot['kind']) && is_string($snapshot['kind']) ? $snapshot['kind'] : 'physical',
            productAttributes: $productAttrs,
            categories: self::stringList($snapshot['categories'] ?? null),
            collections: self::stringList($snapshot['collections'] ?? null),
            variants: self::hydrateVariants($snapshot['variants'] ?? null),
            priceMinMinor: Rows::nullableInt($row, 'price_min_minor'),
            priceMaxMinor: Rows::nullableInt($row, 'price_max_minor'),
            currency: isset($snapshot['currency']) && is_string($snapshot['currency']) ? $snapshot['currency'] : null,
            inStock: Rows::bool($row, 'in_stock'),
            snapshot: $snapshot,
            updatedAt: Rows::date($row, 'updated_at'),
        );
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];

        foreach ($raw as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /** @return list<StorefrontVariantView> */
    private static function hydrateVariants(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $variants = [];

        foreach ($raw as $v) {
            if (! is_array($v) || ! isset($v['id'], $v['sku']) || ! is_string($v['id']) || ! is_string($v['sku'])) {
                continue;
            }

            $opts = [];
            if (isset($v['options']) && is_array($v['options'])) {
                foreach ($v['options'] as $ok => $ov) {
                    if (is_string($ov)) {
                        $opts[(string) $ok] = $ov;
                    }
                }
            }

            $effAttrs = [];
            if (isset($v['effective_attributes']) && is_array($v['effective_attributes'])) {
                foreach ($v['effective_attributes'] as $ak => $av) {
                    $effAttrs[(string) $ak] = $av;
                }
            }

            $variants[] = new StorefrontVariantView(
                id: new VariantId($v['id']),
                sku: $v['sku'],
                options: $opts,
                effectiveAttributes: $effAttrs,
                priceMinor: isset($v['price_minor']) && is_int($v['price_minor']) ? $v['price_minor'] : null,
                compareAtMinor: isset($v['compare_at_minor']) && is_int($v['compare_at_minor']) ? $v['compare_at_minor'] : null,
                currency: isset($v['currency']) && is_string($v['currency']) ? $v['currency'] : null,
                taxIncluded: isset($v['tax_included']) && is_bool($v['tax_included']) && $v['tax_included'],
                inStock: isset($v['in_stock']) && is_bool($v['in_stock']) && $v['in_stock'],
                position: isset($v['position']) && is_int($v['position']) ? $v['position'] : 0,
            );
        }

        return $variants;
    }
}
