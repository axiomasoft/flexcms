<?php

declare(strict_types=1);

namespace Commerz\Catalog\Projection\Internal;

use Commerz\Catalog\Common\Internal\Documents;
use Commerz\Catalog\Listings\Enums\ListingStatus;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\Products\Enums\ProductStatus;
use Commerz\Catalog\ProductTypes\Enums\AttributeLevel;
use Commerz\Catalog\Projection\Contracts\SellableCatalogProjection;
use Commerz\Catalog\Projection\Data\ListStorefrontProducts;
use Commerz\Catalog\Projection\Data\StorefrontProductView;
use Commerz\Catalog\Projection\Exceptions\StorefrontProductNotFound;
use Commerz\Configuration\CommerzOptions;
use Commerz\Errors\InvalidCommand;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Pagination\Cursor;
use Commerz\Pagination\Page;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\ChannelView;
use Commerz\Stores\Enums\ChannelStatus;
use Commerz\Stores\Exceptions\ChannelNotFound;
use Commerz\Time\Contracts\Clock;
use Commerz\Time\PgTimestamp;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;

/**
 * Keyset-streamed, chunk-batched storefront projection capable of rebuilding 1M+ product channels
 * with bounded O(batch) memory and zero N+1 queries.
 */
#[Internal]
final readonly class DatabaseStorefrontProjection implements SellableCatalogProjection
{
    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private const int REBUILD_BATCH_SIZE = 250;

    private StorefrontBatchLoader $loader;

    public function __construct(
        private ConnectionResolverInterface $connections,
        private CommerzOptions $config,
        private TableNames $tables,
        private Transactions $transactions,
        private Channels $channels,
        private Clock $clock,
        private Container $container,
    ) {
        $this->loader = new StorefrontBatchLoader($this->tables, $this->container);
    }

    public function find(ChannelId $channel, string $locale, ProductId $product): ?StorefrontProductView
    {
        $row = $this->db()->table($this->tables->table('storefront_products'))
            ->where('channel_id', $channel->value)
            ->where('locale', $locale)
            ->where('product_id', $product->value)
            ->first();

        return $row === null ? null : StorefrontSnapshotBuilder::hydrateView($row);
    }

    public function get(ChannelId $channel, string $locale, ProductId $product): StorefrontProductView
    {
        return $this->find($channel, $locale, $product)
            ?? throw new StorefrontProductNotFound("{$channel->value}:{$locale}:{$product->value}");
    }

    public function findByHandle(ChannelId $channel, string $locale, string $handle): ?StorefrontProductView
    {
        $db = $this->db();
        $builder = $db->table($this->tables->table('storefront_products'))
            ->where('channel_id', $channel->value)
            ->where('locale', $locale);

        if ($db instanceof Connection && $db->getDriverName() === 'pgsql') {
            $builder->whereRaw("snapshot ->> 'handle' = ?", [$handle]);
        } else {
            $builder->whereRaw("json_extract(snapshot, '$.handle') = ?", [$handle]);
        }

        $row = $builder->first();

        return $row === null ? null : StorefrontSnapshotBuilder::hydrateView($row);
    }

    public function list(ListStorefrontProducts $query): Page
    {
        $builder = $this->db()->table($this->tables->table('storefront_products'))
            ->where('channel_id', $query->channel->value)
            ->where('locale', $query->locale)
            ->orderBy('product_id')
            ->limit($query->first + 1);

        if ($query->inStock !== null) {
            $builder->where('in_stock', $query->inStock);
        }

        if ($query->minPriceMinor !== null) {
            $builder->whereNotNull('price_max_minor')
                ->where('price_max_minor', '>=', $query->minPriceMinor);
        }

        if ($query->maxPriceMinor !== null) {
            $builder->whereNotNull('price_min_minor')
                ->where('price_min_minor', '<=', $query->maxPriceMinor);
        }

        if ($query->after instanceof Cursor) {
            $afterId = strtolower($query->after->position());

            if (preg_match(self::UUID, $afterId) !== 1) {
                throw new InvalidCommand('after', 'is not a valid cursor', 'common.invalid_cursor');
            }

            $builder->where('product_id', '>', $afterId);
        }

        $rows = array_values($builder->get()->all());
        $more = count($rows) > $query->first;
        $views = array_map(StorefrontSnapshotBuilder::hydrateView(...), array_slice($rows, 0, $query->first));

        return new Page(
            $views,
            $more && $views !== [] ? Cursor::after(array_last($views)->product->value) : null,
        );
    }

    public function projectProduct(ProductId $product, ?ChannelId $channel = null): int
    {
        $db = $this->db();
        $storefrontTable = $this->tables->table('storefront_products');
        $productRow = $db->table($this->tables->table('products').' as p')
            ->join($this->tables->table('product_types').' as t', 't.id', '=', 'p.product_type_id')
            ->where('p.id', $product->value)
            ->select('p.*', 't.kind as product_kind')
            ->first();

        if ($productRow === null || Rows::string($productRow, 'status') !== ProductStatus::Active->value) {
            $this->transactions->run(function () use ($db, $storefrontTable, $product, $channel): void {
                $delete = $db->table($storefrontTable)->where('product_id', $product->value);
                if ($channel instanceof ChannelId) {
                    $delete->where('channel_id', $channel->value);
                }
                $delete->delete();
            });

            return 0;
        }

        $listingQuery = $db->table($this->tables->table('listings'))->where('product_id', $product->value);

        if ($channel instanceof ChannelId) {
            $listingQuery->where('channel_id', $channel->value);
        }

        $listingsByChannel = [];

        foreach ($listingQuery->get() as $listingRow) {
            $listingsByChannel[Rows::string($listingRow, 'channel_id')] = $listingRow;
        }

        $targetChannels = $channel instanceof ChannelId
            ? [$channel->value => true]
            : array_fill_keys(array_keys($listingsByChannel), true);

        if (! $channel instanceof ChannelId) {
            foreach ($db->table($storefrontTable)->where('product_id', $product->value)->distinct()->pluck('channel_id')->all() as $existingChannel) {
                if (is_string($existingChannel)) {
                    $targetChannels[$existingChannel] = true;
                }
            }
        }

        $now = PgTimestamp::current($this->clock);
        $hasCollections = $this->loader->hasCollectionsTable($db);
        $written = 0;

        foreach (array_keys($targetChannels) as $channelIdStr) {
            $channelId = new ChannelId($channelIdStr);
            $listing = $listingsByChannel[$channelIdStr] ?? null;

            if ($listing === null || ! self::isListingLive($listing, $now)) {
                $this->transactions->run(static fn () => $db->table($storefrontTable)
                    ->where('channel_id', $channelIdStr)
                    ->where('product_id', $product->value)
                    ->delete());

                continue;
            }

            try {
                $channelView = $this->channels->find($channelId);
            } catch (ChannelNotFound) {
                $channelView = null;
            }

            if (! $channelView instanceof ChannelView || $channelView->status !== ChannelStatus::Active) {
                $this->transactions->run(static fn () => $db->table($storefrontTable)
                    ->where('channel_id', $channelIdStr)
                    ->where('product_id', $product->value)
                    ->delete());

                continue;
            }

            $written += $this->materializeBatch($db, [$productRow], $channelView, $now, $hasCollections);
        }

        return $written;
    }

    public function projectChannel(ChannelId $channel): int
    {
        $db = $this->db();
        $storefrontTable = $this->tables->table('storefront_products');

        try {
            $channelView = $this->channels->find($channel);
        } catch (ChannelNotFound) {
            $channelView = null;
        }

        if (! $channelView instanceof ChannelView || $channelView->status !== ChannelStatus::Active) {
            $this->transactions->run(static fn () => $db->table($storefrontTable)->where('channel_id', $channel->value)->delete());

            return 0;
        }

        $now = PgTimestamp::current($this->clock);
        $moment = PgTimestamp::format($now);
        $listingsTable = $this->tables->table('listings');
        $productsTable = $this->tables->table('products');
        $typesTable = $this->tables->table('product_types');

        // Set-based stale removal: zero memory proportional to catalog size, safe for 1M+ products.
        $this->transactions->run(static function () use ($db, $storefrontTable, $listingsTable, $productsTable, $channel, $moment): void {
            $db->table($storefrontTable)
                ->where('channel_id', $channel->value)
                ->whereNotExists(static fn (Builder $sub): Builder => $sub->selectRaw('1')
                    ->from($listingsTable.' as l')
                    ->join($productsTable.' as p', 'p.id', '=', 'l.product_id')
                    ->whereColumn('l.product_id', $storefrontTable.'.product_id')
                    ->where('l.channel_id', $channel->value)
                    ->where('l.status', ListingStatus::Published->value)
                    ->where('p.status', ProductStatus::Active->value)
                    ->where(static fn (Builder $q): Builder => $q->whereNull('l.available_from')->orWhere('l.available_from', '<=', $moment))
                    ->where(static fn (Builder $q): Builder => $q->whereNull('l.available_until')->orWhere('l.available_until', '>', $moment)))
                ->delete();
        });

        $hasCollections = $this->loader->hasCollectionsTable($db);
        $lastId = null;
        $written = 0;

        while (true) {
            $query = $db->table($listingsTable.' as l')
                ->join($productsTable.' as p', 'p.id', '=', 'l.product_id')
                ->join($typesTable.' as t', 't.id', '=', 'p.product_type_id')
                ->where('l.channel_id', $channel->value)
                ->where('l.status', ListingStatus::Published->value)
                ->where('p.status', ProductStatus::Active->value)
                ->where(static fn (Builder $q): Builder => $q->whereNull('l.available_from')->orWhere('l.available_from', '<=', $moment))
                ->where(static fn (Builder $q): Builder => $q->whereNull('l.available_until')->orWhere('l.available_until', '>', $moment))
                ->orderBy('p.id')
                ->limit(self::REBUILD_BATCH_SIZE)
                ->select('p.*', 't.kind as product_kind');

            if ($lastId !== null) {
                $query->where('p.id', '>', $lastId);
            }

            $batch = array_values(array_filter($query->get()->all(), is_object(...)));

            if ($batch === []) {
                break;
            }

            $written += $this->materializeBatch($db, $batch, $channelView, $now, $hasCollections);
            $lastId = Rows::string(array_last($batch), 'id');

            if (count($batch) < self::REBUILD_BATCH_SIZE) {
                break;
            }
        }

        return $written;
    }

    public function rebuild(ChannelId $channel): int
    {
        return $this->projectChannel($channel);
    }

    public function rebuildProduct(ProductId $product, ?ChannelId $channel = null): int
    {
        return $this->projectProduct($product, $channel);
    }

    /**
     * @param  list<object>  $productRows
     */
    private function materializeBatch(
        ConnectionInterface $db,
        array $productRows,
        ChannelView $channel,
        DateTimeImmutable $now,
        bool $hasCollections,
    ): int {
        if ($productRows === []) {
            return 0;
        }

        $productIds = array_map(static fn (object $row): string => Rows::string($row, 'id'), $productRows);
        $typeIds = array_map(static fn (object $row): string => Rows::string($row, 'product_type_id'), $productRows);

        $variantsByProduct = $this->loader->activeVariants($db, $productIds);
        $slotsByType = $this->loader->slotLevels($db, $typeIds);
        $categoriesByProduct = $this->loader->categoryCodes($db, $productIds);
        $collectionsByProduct = $this->loader->collectionCodes($db, $productIds, $hasCollections);

        $allVariantIds = [];
        $variantDocs = [];
        $allAttrCodes = [];

        foreach ($productRows as $productRow) {
            $productDoc = Documents::decode(Rows::string($productRow, 'attributes'));
            array_push($allAttrCodes, ...array_map(strval(...), array_keys($productDoc)));
        }

        foreach ($variantsByProduct as $variantList) {
            foreach ($variantList as $variantRow) {
                $vId = Rows::string($variantRow, 'id');
                $allVariantIds[] = $vId;
                $doc = Documents::decode(Rows::string($variantRow, 'attributes'));
                $variantDocs[$vId] = $doc;
                array_push($allAttrCodes, ...array_map(strval(...), array_keys($doc)));
            }
        }

        $retired = $this->loader->retiredCodes($db, $allAttrCodes);
        $inStockByVariant = $this->loader->stock($channel->id, $allVariantIds);
        $locales = $channel->locales !== [] ? array_values(array_unique($channel->locales)) : [$channel->defaultLocale];
        $updatedAt = PgTimestamp::format($now);
        $rowsToUpsert = [];

        $overridableByType = [];

        foreach ($slotsByType as $typeId => $slotLevels) {
            $overridableByType[$typeId] = array_keys(array_filter(
                $slotLevels,
                static fn (AttributeLevel $level): bool => $level === AttributeLevel::OverridableVariant,
            ));
        }

        foreach ($locales as $locale) {
            $pricesByVariant = $this->loader->prices($channel, $locale, $now, $allVariantIds);
            $optionsByVariant = $this->loader->options($db, $allVariantIds, $locale);

            foreach ($productRows as $productRow) {
                $productId = Rows::string($productRow, 'id');
                $typeId = Rows::string($productRow, 'product_type_id');
                $rowsToUpsert[] = StorefrontSnapshotBuilder::buildRow(
                    productRow: $productRow,
                    channel: $channel,
                    locale: $locale,
                    variantRows: $variantsByProduct[$productId] ?? [],
                    variantDocs: $variantDocs,
                    slotLevels: $slotsByType[$typeId] ?? [],
                    overridableCodes: $overridableByType[$typeId] ?? [],
                    retired: $retired,
                    pricesByVariant: $pricesByVariant,
                    inStockByVariant: $inStockByVariant,
                    optionsByVariant: $optionsByVariant,
                    categories: $categoriesByProduct[$productId] ?? [],
                    collections: $collectionsByProduct[$productId] ?? [],
                    updatedAt: $updatedAt,
                );
            }
        }

        $storefrontTable = $this->tables->table('storefront_products');

        $this->transactions->run(static function () use ($db, $storefrontTable, $channel, $productIds, $locales, $rowsToUpsert): void {
            $db->table($storefrontTable)
                ->where('channel_id', $channel->id->value)
                ->whereIn('product_id', $productIds)
                ->whereNotIn('locale', $locales)
                ->delete();

            foreach (array_chunk($rowsToUpsert, 250) as $chunk) {
                $db->table($storefrontTable)->upsert(
                    $chunk,
                    ['channel_id', 'locale', 'product_id'],
                    ['snapshot', 'price_min_minor', 'price_max_minor', 'in_stock', 'updated_at'],
                );
            }
        });

        return count($rowsToUpsert);
    }

    private static function isListingLive(object $listing, DateTimeImmutable $now): bool
    {
        if (Rows::string($listing, 'status') !== ListingStatus::Published->value) {
            return false;
        }

        $from = Rows::nullableString($listing, 'available_from');
        $until = Rows::nullableString($listing, 'available_until');

        if ($from !== null && $now < new DateTimeImmutable($from)) {
            return false;
        }

        if ($until !== null && $now >= new DateTimeImmutable($until)) {
            return false;
        }

        return true;
    }

    private function db(): ConnectionInterface
    {
        return $this->connections->connection($this->config->connection);
    }
}
