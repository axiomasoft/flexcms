<?php

declare(strict_types=1);

namespace Commerz\Catalog\Search\Internal;

use Closure;
use Commerz\Catalog\Categories\Data\CategoryId;
use Commerz\Catalog\Common\Internal\BatchAttributeProcessor;
use Commerz\Catalog\Listings\Enums\ListingStatus;
use Commerz\Catalog\Products\Data\AttributeFilter;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\Products\Enums\ProductStatus;
use Commerz\Catalog\Products\Internal\FilterCompiler;
use Commerz\Catalog\ProductTypes\Data\ProductTypeId;
use Commerz\Catalog\Search\Contracts\CatalogSearchPort;
use Commerz\Catalog\Search\Data\CatalogSearchQuery;
use Commerz\Catalog\Search\Data\CatalogSearchResult;
use Commerz\Catalog\Search\Enums\FacetKind;
use Commerz\Catalog\Search\Enums\SearchSort;
use Commerz\Catalog\Variants\Enums\VariantStatus;
use Commerz\Configuration\CommerzOptions;
use Commerz\Pagination\Page;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Commerz\Stores\Data\ChannelId;
use Commerz\Time\Contracts\Clock;
use Commerz\Time\PgTimestamp;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Override;
use Packman\Attributes\Internal;

/**
 * Built-in PostgreSQL implementation of `CatalogSearchPort` over `cmz_attribute_index` and `cmz_variant_option_values`.
 *
 * Computes exact totals, total-order keyset cursors (zero duplicates/gaps), and disjunctive facet distributions while
 * enforcing CAT-03 (every filter holds on one and the same active variant).
 */
#[Internal]
final readonly class PgCatalogSearch implements CatalogSearchPort
{
    /** Pure literal SQL expressions for exact integer relevance scoring (zero float drift, zero dynamic SQL). */
    private const string PG_RELEVANCE_SQL = '(case when lower(p.handle) = lower(?) then 100 else 0 end)'
        ." + (case when p.handle ilike ? escape '\\' then 60 else 0 end)"
        ." + (case when p.handle ilike ? escape '\\' then 40 else 0 end)"
        ." + (case when p.name::text ilike ? escape '\\' then 30 else 0 end)"
        ." + (case when coalesce(p.description::text, '') ilike ? escape '\\' then 10 else 0 end)";

    private const string SQLITE_RELEVANCE_SQL = '(case when lower(p.handle) = lower(?) then 100 else 0 end)'
        ." + (case when lower(p.handle) like lower(?) escape '\\' then 60 else 0 end)"
        ." + (case when lower(p.handle) like lower(?) escape '\\' then 40 else 0 end)"
        ." + (case when lower(p.name) like lower(?) escape '\\' then 30 else 0 end)"
        ." + (case when lower(coalesce(p.description, '')) like lower(?) escape '\\' then 10 else 0 end)";

    public function __construct(
        private ConnectionResolverInterface $connections,
        private CommerzOptions $config,
        private TableNames $tables,
        private BatchAttributeProcessor $attributes,
        private FilterCompiler $filters,
        private SearchFacetAggregator $facets,
        private SearchProductHydrator $hydrator,
        private Clock $clock,
    ) {}

    #[Override]
    public function search(CatalogSearchQuery $query): CatalogSearchResult
    {
        $db = $this->db();
        $isPg = $db instanceof Connection && $db->getDriverName() === 'pgsql';

        $cursor = $query->after !== null ? SearchCursor::decode($query->after, $query->sort) : null;

        // Preload all attribute definitions referenced by filters or facets in one pass.
        $attributeDefinitions = $this->attributes->readDefinitions($db, $this->collectAttributeCodes($query));

        // Compile all main filters upfront so invalid filters fail fast before executing queries.
        $mainConditions = $this->filters->compileWithDefinitions($db, $query->filters, $attributeDefinitions, $isPg);

        $makeBaseBuilder = fn (bool $includeVariantConditions): Builder => $this->baseProductBuilder(
            $db,
            $query,
            $includeVariantConditions ? ($mainConditions ?? []) : [],
            $isPg,
            $includeVariantConditions,
        );
        $executeWithCte = fn (Builder $builder, ?CategoryId $category): array => $this->executeWithCategoryCte($db, $builder, $category);

        if ($mainConditions === null) {
            $facets = $this->facets->compute($db, $query, $attributeDefinitions, $isPg, $makeBaseBuilder, $executeWithCte, onlyDisjunctive: true);

            return new CatalogSearchResult(new Page([]), 0, $facets);
        }

        $total = $this->countMatches($db, $query, $mainConditions, $isPg);
        $facets = $this->facets->compute($db, $query, $attributeDefinitions, $isPg, $makeBaseBuilder, $executeWithCte, onlyDisjunctive: $total === 0);

        if ($total === 0) {
            return new CatalogSearchResult(new Page([]), 0, $facets);
        }

        $rows = $this->fetchPageRows($db, $query, $mainConditions, $cursor, $isPg);
        $hasMore = count($rows) > $query->first;
        $pageRows = array_slice($rows, 0, $query->first);
        $views = $this->hydrator->hydrate($db, $pageRows);

        $nextCursor = null;

        if ($hasMore && $pageRows !== []) {
            $lastRow = array_last($pageRows);
            $nextCursor = new SearchCursor(
                sort: $query->sort,
                id: Rows::string($lastRow, 'id'),
                handle: Rows::string($lastRow, 'handle'),
                createdAt: ($query->sort === SearchSort::Newest || $query->sort === SearchSort::Oldest)
                    ? Rows::string($lastRow, 'created_at')
                    : null,
                relevance: $query->sort === SearchSort::Relevance
                    ? Rows::int($lastRow, 'search_relevance')
                    : null,
            )->toCursor();
        }

        return new CatalogSearchResult(new Page($views, $nextCursor), $total, $facets);
    }

    /**
     * Built-in PG adapter queries `cmz_products` and `cmz_attribute_index` directly; indexing is a live no-op.
     *
     * @param  list<ProductId>  $productIds
     */
    #[Override]
    public function indexProducts(array $productIds): void {}

    /**
     * Built-in PG adapter queries live catalog tables directly; removal is a no-op.
     *
     * @param  list<ProductId>  $productIds
     */
    #[Override]
    public function removeProducts(array $productIds): void {}

    /**
     * @param  list<Closure(Builder): void>  $conditions
     */
    private function countMatches(ConnectionInterface $db, CatalogSearchQuery $query, array $conditions, bool $isPg): int
    {
        $builder = $this->baseProductBuilder($db, $query, $conditions, $isPg);
        $builder->selectRaw('count(*) as aggregate');

        $rows = $this->executeWithCategoryCte($db, $builder, $query->category);
        $first = $rows[0] ?? null;

        return is_object($first) ? Rows::int($first, 'aggregate') : 0;
    }

    /**
     * @param  list<Closure(Builder): void>  $conditions
     * @return list<object>
     */
    private function fetchPageRows(
        ConnectionInterface $db,
        CatalogSearchQuery $query,
        array $conditions,
        ?SearchCursor $cursor,
        bool $isPg,
    ): array {
        $builder = $this->baseProductBuilder($db, $query, $conditions, $isPg);

        if ($query->sort === SearchSort::Relevance) {
            $builder->select('p.*');

            if ($query->term === null) {
                $builder->selectRaw('0 as search_relevance');

                if ($cursor instanceof SearchCursor) {
                    $idCast = $isPg ? '?::uuid' : '?';
                    $builder->whereRaw("(p.handle > ? or (p.handle = ? and p.id > {$idCast}))", [$cursor->handle, $cursor->handle, $cursor->id]);
                }
            } else {
                $escaped = self::escapeLike($query->term);
                $scoreBindings = [$query->term, $escaped.'%', '%'.$escaped.'%', '%'.$escaped.'%', '%'.$escaped.'%'];
                $relevanceSql = $isPg ? self::PG_RELEVANCE_SQL : self::SQLITE_RELEVANCE_SQL;
                $idCast = $isPg ? '?::uuid' : '?';

                $builder->selectRaw("({$relevanceSql}) as search_relevance", $scoreBindings);

                if ($cursor instanceof SearchCursor) {
                    $relevance = $cursor->relevance ?? 0;
                    $cursorBindings = [...$scoreBindings, $relevance, ...$scoreBindings, $relevance, $cursor->handle, $cursor->handle, $cursor->id];
                    $builder->whereRaw(
                        "(({$relevanceSql}) < ? or (({$relevanceSql}) = ? and (p.handle > ? or (p.handle = ? and p.id > {$idCast}))))",
                        $cursorBindings,
                    );
                }
            }

            $builder->orderByDesc('search_relevance')
                ->orderBy('p.handle')
                ->orderBy('p.id');
        } else {
            $builder->select('p.*');
            $this->applyOrderingAndCursor($builder, $query->sort, $cursor, $isPg);
        }

        $builder->limit($query->first + 1);

        return $this->executeWithCategoryCte($db, $builder, $query->category);
    }

    private function applyOrderingAndCursor(Builder $builder, SearchSort $sort, ?SearchCursor $cursor, bool $isPg): void
    {
        $idCast = $isPg ? '?::uuid' : '?';
        $tsCast = $isPg ? '?::timestamptz' : '?';

        match ($sort) {
            SearchSort::HandleAsc => $builder->orderBy('p.handle')->orderBy('p.id'),
            SearchSort::HandleDesc => $builder->orderByDesc('p.handle')->orderByDesc('p.id'),
            SearchSort::Newest => $builder->orderByDesc('p.created_at')->orderByDesc('p.id'),
            SearchSort::Oldest => $builder->orderBy('p.created_at')->orderBy('p.id'),
            SearchSort::Relevance => $builder->orderBy('p.handle')->orderBy('p.id'),
        };

        if (! $cursor instanceof SearchCursor) {
            return;
        }

        match ($sort) {
            SearchSort::HandleAsc => $builder->whereRaw(
                "(p.handle > ? or (p.handle = ? and p.id > {$idCast}))",
                [$cursor->handle, $cursor->handle, $cursor->id],
            ),
            SearchSort::HandleDesc => $builder->whereRaw(
                "(p.handle < ? or (p.handle = ? and p.id < {$idCast}))",
                [$cursor->handle, $cursor->handle, $cursor->id],
            ),
            SearchSort::Newest => $builder->whereRaw(
                "(p.created_at < {$tsCast} or (p.created_at = {$tsCast} and p.id < {$idCast}))",
                [(string) $cursor->createdAt, (string) $cursor->createdAt, $cursor->id],
            ),
            SearchSort::Oldest => $builder->whereRaw(
                "(p.created_at > {$tsCast} or (p.created_at = {$tsCast} and p.id > {$idCast}))",
                [(string) $cursor->createdAt, (string) $cursor->createdAt, $cursor->id],
            ),
            SearchSort::Relevance => null,
        };
    }

    /**
     * @param  list<Closure(Builder): void>  $conditions
     */
    private function baseProductBuilder(
        ConnectionInterface $db,
        CatalogSearchQuery $query,
        array $conditions,
        bool $isPg,
        bool $includeVariantConditions = true,
    ): Builder {
        $products = $db->table($this->tables->table('products').' as p');

        if ($query->type instanceof ProductTypeId) {
            $products->where('p.product_type_id', $query->type->value);
        }

        if ($query->channel instanceof ChannelId) {
            $products->where('p.status', ProductStatus::Active->value);
            $this->applyChannelFilter($products, $query->channel, $query->at);
        } elseif ($query->status instanceof ProductStatus) {
            $products->where('p.status', $query->status->value);
        } else {
            $products->where('p.status', '<>', ProductStatus::Archived->value);
        }

        if ($query->category instanceof CategoryId) {
            $assignments = $this->tables->table('category_products');
            $products->whereExists(static fn (Builder $cp): Builder => $cp->selectRaw('1')
                ->from($assignments.' as cp')
                ->whereColumn('cp.product_id', 'p.id')
                ->whereIn('cp.category_id', static fn (Builder $sub): Builder => $sub->select('id')->from('sub')));
        }

        if ($query->term !== null) {
            $this->applyTermFilter($products, $query->term, $query->locale, $isPg);
        }

        if ($includeVariantConditions && $conditions !== []) {
            $variants = $this->tables->table('variants');
            $products->whereExists(static function (Builder $v) use ($variants, $conditions): void {
                $v->selectRaw('1')
                    ->from($variants.' as v')
                    ->whereColumn('v.product_id', 'p.id')
                    ->where('v.status', VariantStatus::Active->value);

                foreach ($conditions as $condition) {
                    $condition($v);
                }
            });
        }

        return $products;
    }

    private function applyChannelFilter(Builder $products, ChannelId $channel, ?DateTimeImmutable $at): void
    {
        $listings = $this->tables->table('listings');
        $moment = $at instanceof DateTimeImmutable
            ? PgTimestamp::format($at)
            : PgTimestamp::now($this->clock);

        $products->whereExists(static fn (Builder $l): Builder => $l->selectRaw('1')
            ->from($listings.' as l')
            ->whereColumn('l.product_id', 'p.id')
            ->where('l.channel_id', $channel->value)
            ->where('l.status', ListingStatus::Published->value)
            ->where(static fn (Builder $from): Builder => $from->whereNull('l.available_from')->orWhere('l.available_from', '<=', $moment))
            ->where(static fn (Builder $until): Builder => $until->whereNull('l.available_until')->orWhere('l.available_until', '>', $moment)));
    }

    private function applyTermFilter(Builder $products, string $term, ?string $locale, bool $isPg): void
    {
        $pattern = '%'.self::escapeLike($term).'%';
        $productsTable = $this->tables->table('products');
        $variants = $this->tables->table('variants');
        $index = $this->tables->table('attribute_index');

        if ($isPg) {
            $db = $products->getConnection();
            $hasJsonEscape = str_contains($term, '"') || str_contains($term, '\\');

            $productMatches = $db->table($productsTable.' as tp')->select('tp.id');
            if ($locale !== null && $hasJsonEscape) {
                $productMatches->whereRaw(
                    "(tp.search_text ilike ? escape '\\' or coalesce(tp.name ->> ?, '') ilike ? escape '\\')",
                    [$pattern, $locale, $pattern],
                );
            } elseif ($locale !== null) {
                $productMatches->whereRaw(
                    "tp.search_text ilike ? escape '\\' and (tp.handle ilike ? escape '\\' or tp.name::text ilike ? escape '\\' or coalesce(tp.description::text, '') ilike ? escape '\\' or coalesce(tp.name ->> ?, '') ilike ? escape '\\')",
                    [$pattern, $pattern, $pattern, $pattern, $locale, $pattern],
                );
            } else {
                $productMatches->whereRaw(
                    "tp.search_text ilike ? escape '\\' and (tp.handle ilike ? escape '\\' or tp.name::text ilike ? escape '\\' or coalesce(tp.description::text, '') ilike ? escape '\\')",
                    [$pattern, $pattern, $pattern, $pattern],
                );
            }

            $variantMatches = $db->table($variants.' as sv')
                ->select('sv.product_id as id')
                ->where('sv.status', VariantStatus::Active->value)
                ->whereRaw("sv.sku ilike ? escape '\\'", [$pattern]);

            $indexMatches = $db->table($index.' as si')
                ->select('si.product_id as id')
                ->whereNotNull('si.term')
                ->whereRaw("si.term ilike ? escape '\\'", [$pattern]);

            $products->whereIn('p.id', $productMatches->union($variantMatches)->union($indexMatches));

            return;
        }

        $products->where(static function (Builder $q) use ($pattern, $variants, $index): void {
            $q->whereRaw("lower(p.handle) like lower(?) escape '\\'", [$pattern])
                ->orWhereRaw("lower(p.name) like lower(?) escape '\\'", [$pattern])
                ->orWhereRaw("lower(coalesce(p.description, '')) like lower(?) escape '\\'", [$pattern])
                ->orWhereExists(static fn (Builder $sv): Builder => $sv->selectRaw('1')
                    ->from($variants.' as sv')
                    ->whereColumn('sv.product_id', 'p.id')
                    ->where('sv.status', VariantStatus::Active->value)
                    ->whereRaw("lower(sv.sku) like lower(?) escape '\\'", [$pattern]))
                ->orWhereExists(static fn (Builder $si): Builder => $si->selectRaw('1')
                    ->from($index.' as si')
                    ->whereColumn('si.product_id', 'p.id')
                    ->whereRaw("lower(si.term) like lower(?) escape '\\'", [$pattern]));
        });
    }

    /** @return list<string> */
    private function collectAttributeCodes(CatalogSearchQuery $query): array
    {
        $codes = [];

        foreach ($query->filters as $filter) {
            if ($filter instanceof AttributeFilter) {
                $codes[] = $filter->attribute;
            }
        }

        foreach ($query->facets as $facet) {
            if ($facet->kind !== FacetKind::Option) {
                $codes[] = $facet->code;
            }
        }

        return array_values(array_unique($codes));
    }

    /** @return list<object> */
    private function executeWithCategoryCte(ConnectionInterface $db, Builder $builder, ?CategoryId $category): array
    {
        if (! $category instanceof CategoryId) {
            return array_values(array_filter($builder->get()->all(), is_object(...)));
        }

        $categories = $builder->getGrammar()->wrapTable($this->tables->table('categories'));
        $subtree = "with recursive sub as (select id from {$categories} where id = ?"
            ." union all select c.id from {$categories} c join sub on c.parent_id = sub.id) ";

        return array_values(array_filter(
            $db->select($subtree.$builder->toSql(), [$category->value, ...$builder->getBindings()]),
            is_object(...),
        ));
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function db(): ConnectionInterface
    {
        return $this->connections->connection($this->config->connection);
    }
}
