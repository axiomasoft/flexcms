<?php

declare(strict_types=1);

namespace Commerz\Catalog\Projection\Internal;

use Commerz\Catalog\Attributes\Enums\AttributeStatus;
use Commerz\Catalog\Collections\Enums\CollectionStatus;
use Commerz\Catalog\ProductTypes\Enums\AttributeLevel;
use Commerz\Catalog\Variants\Enums\VariantStatus;
use Commerz\Context\CommerceContext;
use Commerz\Identity\SellableRef;
use Commerz\Ports\Prices\Contracts\PriceResolver;
use Commerz\Ports\Prices\Data\ResolvedPrice;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Ports\Prices\Exceptions\PriceNotFound;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Data\AvailabilityLine;
use Commerz\Ports\Stock\Data\CheckAvailability;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\ChannelView;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Packman\Attributes\Internal;

/**
 * Loads storefront projection inputs in bounded chunks (zero N+1 queries, safe below PG parameter limits).
 */
#[Internal]
final readonly class StorefrontBatchLoader
{
    private const int CHUNK_SIZE = 500;

    public function __construct(
        private TableNames $tables,
        private Container $container,
    ) {}

    /**
     * @param  list<string>  $productIds
     * @return array<string, list<object>> product id => active variant rows in display order
     */
    public function activeVariants(ConnectionInterface $db, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $grouped = [];

        foreach (array_chunk(array_values(array_unique($productIds)), self::CHUNK_SIZE) as $chunk) {
            $rows = $db->table($this->tables->table('variants'))
                ->whereIn('product_id', $chunk)
                ->where('status', VariantStatus::Active->value)
                ->orderBy('product_id')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $grouped[Rows::string($row, 'product_id')][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * @param  list<string>  $typeIds
     * @return array<string, array<string, AttributeLevel>> type id => attribute code => level
     */
    public function slotLevels(ConnectionInterface $db, array $typeIds): array
    {
        $unique = array_values(array_unique($typeIds));

        if ($unique === []) {
            return [];
        }

        $levels = [];

        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $rows = $db->table($this->tables->table('product_type_attributes').' as s')
                ->join($this->tables->table('attributes').' as a', 'a.id', '=', 's.attribute_id')
                ->whereIn('s.product_type_id', $chunk)
                ->select('s.product_type_id', 'a.code', 's.level')
                ->get();

            foreach ($rows as $row) {
                $levels[Rows::string($row, 'product_type_id')][Rows::string($row, 'code')] = AttributeLevel::from(Rows::string($row, 'level'));
            }
        }

        return $levels;
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, true>
     */
    public function retiredCodes(ConnectionInterface $db, array $codes): array
    {
        $unique = array_values(array_unique($codes));

        if ($unique === []) {
            return [];
        }

        $retired = [];

        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $found = $db->table($this->tables->table('attributes'))
                ->whereIn('code', $chunk)
                ->where('status', AttributeStatus::Retired->value)
                ->pluck('code')
                ->all();

            foreach ($found as $code) {
                if (is_string($code)) {
                    $retired[$code] = true;
                }
            }
        }

        return $retired;
    }

    /**
     * @param  list<string>  $productIds
     * @return array<string, list<string>> product id => unique ordered category codes
     */
    public function categoryCodes(ConnectionInterface $db, array $productIds): array
    {
        $unique = array_values(array_unique($productIds));

        if ($unique === []) {
            return [];
        }

        $seen = [];
        $grouped = [];

        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $rows = $db->table($this->tables->table('category_products').' as cp')
                ->join($this->tables->table('categories').' as c', 'c.id', '=', 'cp.category_id')
                ->whereIn('cp.product_id', $chunk)
                ->orderBy('cp.product_id')
                ->orderBy('cp.position')
                ->select('cp.product_id', 'c.code')
                ->get();

            foreach ($rows as $row) {
                $productId = Rows::string($row, 'product_id');
                $code = Rows::string($row, 'code');

                if (! isset($seen[$productId][$code])) {
                    $seen[$productId][$code] = true;
                    $grouped[$productId][] = $code;
                }
            }
        }

        return $grouped;
    }

    /**
     * @param  list<string>  $productIds
     * @return array<string, list<string>> product id => unique sorted active collection codes
     */
    public function collectionCodes(ConnectionInterface $db, array $productIds, bool $hasCollectionsTable): array
    {
        if (! $hasCollectionsTable) {
            return [];
        }

        $unique = array_values(array_unique($productIds));

        if ($unique === []) {
            return [];
        }

        $collectionsTable = $this->tables->table('collections');
        $seen = [];
        $grouped = [];

        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $rows = $db->table($this->tables->table('collection_products').' as cp')
                ->join($collectionsTable.' as c', 'c.id', '=', 'cp.collection_id')
                ->whereIn('cp.product_id', $chunk)
                ->where('c.status', CollectionStatus::Active->value)
                ->orderBy('cp.product_id')
                ->orderBy('c.code')
                ->select('cp.product_id', 'c.code')
                ->get();

            foreach ($rows as $row) {
                $productId = Rows::string($row, 'product_id');
                $code = Rows::string($row, 'code');

                if (! isset($seen[$productId][$code])) {
                    $seen[$productId][$code] = true;
                    $grouped[$productId][] = $code;
                }
            }
        }

        return $grouped;
    }

    public function hasCollectionsTable(ConnectionInterface $db): bool
    {
        if (! $db instanceof Connection) {
            return true;
        }

        return $db->getSchemaBuilder()->hasTable($this->tables->table('collections'));
    }

    /**
     * @param  list<string>  $variantIds
     * @return array<string, array<string, string>> variant id => option display name => label
     */
    public function options(ConnectionInterface $db, array $variantIds, string $locale): array
    {
        $unique = array_values(array_unique($variantIds));

        if ($unique === []) {
            return [];
        }

        $options = [];

        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $rows = $db->table($this->tables->table('variant_option_values').' as vov')
                ->join($this->tables->table('options').' as o', 'o.id', '=', 'vov.option_id')
                ->join($this->tables->table('option_values').' as ov', 'ov.id', '=', 'vov.option_value_id')
                ->join($this->tables->table('product_options').' as po', static function (JoinClause $join): void {
                    $join->on('po.product_id', '=', 'vov.product_id')->on('po.option_id', '=', 'vov.option_id');
                })
                ->whereIn('vov.variant_id', $chunk)
                ->orderBy('po.position')
                ->orderBy('o.code')
                ->select(['vov.variant_id', 'o.name as option_name', 'o.code as option_code', 'ov.label as value_label'])
                ->get();

            foreach ($rows as $row) {
                $vId = Rows::string($row, 'variant_id');
                $name = Rows::localized($row, 'option_name')->resolve($locale);
                $code = Rows::string($row, 'option_code');
                $key = isset($options[$vId][$name]) ? "{$name} [{$code}]" : $name;
                $options[$vId][$key] = Rows::localized($row, 'value_label')->resolve($locale);
            }
        }

        return $options;
    }

    /**
     * @param  list<string>  $variantIds
     * @return array<string, bool> variant id => sufficient stock for 1 unit
     */
    public function stock(ChannelId $channel, array $variantIds): array
    {
        $unique = array_values(array_unique($variantIds));

        if ($unique === [] || ! $this->container->bound(StockAvailability::class)) {
            return [];
        }

        $availability = $this->container->make(StockAvailability::class);
        $result = [];

        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $lines = array_map(
                static fn (string $id): AvailabilityLine => new AvailabilityLine(SellableRef::of('variant', $id), 1),
                $chunk,
            );

            $answer = $availability->check(new CheckAvailability($channel, $lines));

            foreach ($chunk as $id) {
                $line = $answer->line(SellableRef::of('variant', $id));
                $result[$id] = $line !== null && $line->isSufficient();
            }
        }

        return $result;
    }

    /**
     * Resolves prices in chunks and bisects only failing chunks on partial price coverage,
     * avoiding O(N) individual database queries when a single sellable lacks a price.
     *
     * @param  list<string>  $variantIds
     * @return array<string, ResolvedPrice> variant id => resolved price
     */
    public function prices(ChannelView $channel, string $locale, DateTimeImmutable $now, array $variantIds): array
    {
        $unique = array_values(array_unique($variantIds));

        if ($unique === [] || ! $this->container->bound(PriceResolver::class)) {
            return [];
        }

        $resolver = $this->container->make(PriceResolver::class);
        $context = new CommerceContext(
            channel: $channel->id,
            currency: $channel->defaultCurrency,
            locale: $locale,
            customer: null,
            customerGroups: [],
            at: $now,
        );

        $byVariant = [];

        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $this->resolvePriceSlice($resolver, $context, $chunk, $byVariant);
        }

        return $byVariant;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, ResolvedPrice>  $target
     */
    private function resolvePriceSlice(PriceResolver $resolver, CommerceContext $context, array $ids, array &$target): void
    {
        if ($ids === []) {
            return;
        }

        $requests = array_map(
            static fn (string $id): ResolvePrice => new ResolvePrice(SellableRef::of('variant', $id), 1),
            $ids,
        );

        try {
            $resolved = $resolver->resolveMany($requests, $context);

            foreach ($ids as $idx => $id) {
                if (isset($resolved[$idx])) {
                    $target[$id] = $resolved[$idx];
                }
            }
        } catch (PriceNotFound) {
            if (count($ids) === 1) {
                return;
            }

            $mid = intdiv(count($ids), 2);
            $this->resolvePriceSlice($resolver, $context, array_slice($ids, 0, $mid), $target);
            $this->resolvePriceSlice($resolver, $context, array_slice($ids, $mid), $target);
        }
    }
}
