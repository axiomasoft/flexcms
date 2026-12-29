<?php

declare(strict_types=1);

namespace Commerz\Catalog\Search\Internal;

use Brick\Math\BigDecimal;
use Closure;
use Commerz\Catalog\Attributes\Contracts\AttributeType;
use Commerz\Catalog\Attributes\Enums\FilterOperator;
use Commerz\Catalog\Attributes\Exceptions\AttributeNotFilterable;
use Commerz\Catalog\Attributes\Exceptions\AttributeNotFound;
use Commerz\Catalog\Attributes\Internal\StoredAttribute;
use Commerz\Catalog\Categories\Data\CategoryId;
use Commerz\Catalog\Products\Data\AttributeFilter;
use Commerz\Catalog\Products\Data\VariantFilter;
use Commerz\Catalog\Products\Internal\FilterCompiler;
use Commerz\Catalog\Search\Data\CatalogSearchQuery;
use Commerz\Catalog\Search\Data\FacetDistribution;
use Commerz\Catalog\Search\Data\FacetRequest;
use Commerz\Catalog\Search\Data\FacetValueCount;
use Commerz\Catalog\Search\Enums\FacetKind;
use Commerz\Catalog\Variants\Enums\VariantStatus;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Contributions\Contributions;

/**
 * Computes disjunctive and conjunctive facet distributions for `PgCatalogSearch` over `cmz_attribute_index` and
 * `cmz_variant_option_values`.
 */
#[Internal]
final readonly class SearchFacetAggregator
{
    public function __construct(
        private TableNames $tables,
        private Contributions $contributions,
        private FilterCompiler $filters,
    ) {}

    /**
     * @param  array<string, StoredAttribute>  $attributeDefinitions
     * @param  Closure(bool): Builder  $makeBaseBuilder
     * @param  Closure(Builder, ?CategoryId): list<object>  $executeWithCategoryCte
     * @return array<string, FacetDistribution>
     */
    public function compute(
        ConnectionInterface $db,
        CatalogSearchQuery $query,
        array $attributeDefinitions,
        bool $isPg,
        Closure $makeBaseBuilder,
        Closure $executeWithCategoryCte,
        bool $onlyDisjunctive = false,
    ): array {
        if ($query->facets === []) {
            return [];
        }

        $optionCodes = array_values(array_unique(array_map(static fn (FacetRequest $f): string => $f->code, $query->facets)));
        $optionMap = $this->loadOptionIds($db, $optionCodes);
        $variantFilteredAxes = $this->variantFilteredAxes($query->filters);

        $distributions = [];

        foreach ($query->facets as $request) {
            $resolvedKind = $this->resolveFacetKind($request, $attributeDefinitions, $optionMap, $variantFilteredAxes);

            if ($resolvedKind === null) {
                $distributions[$request->code] = new FacetDistribution(
                    code: $request->code,
                    kind: $request->kind === FacetKind::Auto ? FacetKind::Option : $request->kind,
                    disjunctive: $request->disjunctive,
                    values: [],
                );

                continue;
            }

            if ($onlyDisjunctive && ! $request->disjunctive) {
                $distributions[$request->code] = new FacetDistribution(
                    code: $request->code,
                    kind: $resolvedKind,
                    disjunctive: false,
                    values: [],
                );

                continue;
            }

            $facetFilters = $request->disjunctive
                ? $this->excludeFacetFromFilters($query->filters, $request->code, $resolvedKind)
                : $query->filters;

            $facetConditions = $this->filters->compileWithDefinitions($db, $facetFilters, $attributeDefinitions, $isPg);

            if ($facetConditions === null) {
                $distributions[$request->code] = new FacetDistribution(
                    code: $request->code,
                    kind: $resolvedKind,
                    disjunctive: $request->disjunctive,
                    values: [],
                );

                continue;
            }

            $distributions[$request->code] = $resolvedKind === FacetKind::Option
                ? $this->computeOptionFacet($query, $request, $optionMap[$request->code], $facetConditions, $makeBaseBuilder, $executeWithCategoryCte)
                : $this->computeAttributeFacet($query, $request, $attributeDefinitions[$request->code], $facetConditions, $isPg, $makeBaseBuilder, $executeWithCategoryCte);
        }

        return $distributions;
    }

    /**
     * @param  array<string, StoredAttribute>  $attributeDefinitions
     * @param  array<string, string>  $optionMap
     * @param  array<string, true>  $variantFilteredAxes
     */
    private function resolveFacetKind(
        FacetRequest $request,
        array $attributeDefinitions,
        array $optionMap,
        array $variantFilteredAxes,
    ): ?FacetKind {
        if ($request->kind === FacetKind::Attribute) {
            $definition = $attributeDefinitions[$request->code] ?? throw new AttributeNotFound($request->code);

            if (! $definition->projected()) {
                throw new AttributeNotFilterable($request->code);
            }

            return FacetKind::Attribute;
        }

        if ($request->kind === FacetKind::Option) {
            return isset($optionMap[$request->code]) ? FacetKind::Option : null;
        }

        if (isset($variantFilteredAxes[$request->code], $optionMap[$request->code])) {
            return FacetKind::Option;
        }

        $definition = $attributeDefinitions[$request->code] ?? null;

        if ($definition instanceof StoredAttribute) {
            if (! $definition->projected()) {
                throw new AttributeNotFilterable($request->code);
            }

            return FacetKind::Attribute;
        }

        return isset($optionMap[$request->code]) ? FacetKind::Option : null;
    }

    /**
     * Removes filters targeting the given facet code & kind for disjunctive facet aggregation.
     *
     * @param  list<AttributeFilter|VariantFilter>  $filters
     * @return list<AttributeFilter|VariantFilter>
     */
    private function excludeFacetFromFilters(array $filters, string $code, FacetKind $kind): array
    {
        $remaining = [];

        foreach ($filters as $filter) {
            if ($kind === FacetKind::Attribute && $filter instanceof AttributeFilter) {
                if ($filter->attribute === $code) {
                    continue;
                }

                $remaining[] = $filter;

                continue;
            }

            if ($kind === FacetKind::Option && $filter instanceof VariantFilter) {
                $axes = $filter->axes;
                unset($axes[$code]);

                if ($axes !== []) {
                    $remaining[] = VariantFilter::axes($axes);
                }

                continue;
            }

            $remaining[] = $filter;
        }

        return $remaining;
    }

    /**
     * @param  list<Closure(Builder): void>  $facetConditions
     * @param  Closure(bool): Builder  $makeBaseBuilder
     * @param  Closure(Builder, ?CategoryId): list<object>  $executeWithCategoryCte
     */
    private function computeOptionFacet(
        CatalogSearchQuery $query,
        FacetRequest $request,
        string $optionId,
        array $facetConditions,
        Closure $makeBaseBuilder,
        Closure $executeWithCategoryCte,
    ): FacetDistribution {
        $selected = $this->selectedOptionValues($query->filters, $request->code);

        $builder = $makeBaseBuilder(false);
        $builder->join($this->tables->table('variants').' as v', 'v.product_id', '=', 'p.id')
            ->where('v.status', VariantStatus::Active->value);

        foreach ($facetConditions as $condition) {
            $condition($builder);
        }

        $builder->join($this->tables->table('variant_option_values').' as fvov', 'fvov.variant_id', '=', 'v.id')
            ->where('fvov.option_id', $optionId)
            ->join($this->tables->table('option_values').' as fov', 'fov.id', '=', 'fvov.option_value_id')
            ->selectRaw('fov.code as facet_value, fov.label as facet_label, count(distinct p.id) as facet_count')
            ->groupBy('fov.id', 'fov.code', 'fov.label')
            ->orderByDesc('facet_count')
            ->orderBy('fov.code')
            ->limit($request->maxValues);

        $rows = $executeWithCategoryCte($builder, $query->category);
        $values = [];

        foreach ($rows as $row) {
            $val = Rows::string($row, 'facet_value');
            $values[] = new FacetValueCount(
                value: $val,
                count: Rows::int($row, 'facet_count'),
                selected: isset($selected[$val]),
                label: Rows::localized($row, 'facet_label'),
            );
        }

        return new FacetDistribution(
            code: $request->code,
            kind: FacetKind::Option,
            disjunctive: $request->disjunctive,
            values: $values,
        );
    }

    /**
     * @param  list<Closure(Builder): void>  $facetConditions
     * @param  Closure(bool): Builder  $makeBaseBuilder
     * @param  Closure(Builder, ?CategoryId): list<object>  $executeWithCategoryCte
     */
    private function computeAttributeFacet(
        CatalogSearchQuery $query,
        FacetRequest $request,
        StoredAttribute $definition,
        array $facetConditions,
        bool $isPg,
        Closure $makeBaseBuilder,
        Closure $executeWithCategoryCte,
    ): FacetDistribution {
        $selected = $this->selectedAttributeValues($query->filters, $definition);
        $indexTable = $this->tables->table('attribute_index');
        $variantsTable = $this->tables->table('variants');

        $makeBase = static function () use ($definition, $facetConditions, $indexTable, $variantsTable, $makeBaseBuilder): Builder {
            $builder = $makeBaseBuilder(false);

            if ($facetConditions !== []) {
                $builder->join($variantsTable.' as v', 'v.product_id', '=', 'p.id')
                    ->where('v.status', VariantStatus::Active->value);

                foreach ($facetConditions as $condition) {
                    $condition($builder);
                }

                $builder->join($indexTable.' as fi', 'fi.product_id', '=', 'p.id')
                    ->where('fi.attribute_id', $definition->id)
                    ->where(static fn (Builder $owner): Builder => $owner->whereNull('fi.variant_id')->orWhereColumn('fi.variant_id', 'v.id'));
            } else {
                $builder->join($indexTable.' as fi', 'fi.product_id', '=', 'p.id')
                    ->where('fi.attribute_id', $definition->id)
                    ->where(static function (Builder $owner) use ($variantsTable): void {
                        $owner->whereNull('fi.variant_id')
                            ->orWhereExists(static fn (Builder $av): Builder => $av->selectRaw('1')
                                ->from($variantsTable.' as av')
                                ->whereColumn('av.id', 'fi.variant_id')
                                ->where('av.status', VariantStatus::Active->value));
                    });
            }

            return $builder;
        };

        $column = self::indexColumnForType($definition->type);
        $builder = $makeBase();
        $min = null;
        $max = null;
        $values = [];

        if ($column === 'choice_id') {
            $builder->join($this->tables->table('attribute_choices').' as fac', 'fac.id', '=', 'fi.choice_id')
                ->selectRaw('fac.code as facet_value, fac.label as facet_label, count(distinct p.id) as facet_count')
                ->groupBy('fac.id', 'fac.code', 'fac.label')
                ->orderByDesc('facet_count')
                ->orderBy('fac.code')
                ->limit($request->maxValues);

            foreach ($executeWithCategoryCte($builder, $query->category) as $row) {
                $val = Rows::string($row, 'facet_value');
                $values[] = new FacetValueCount(
                    value: $val,
                    count: Rows::int($row, 'facet_count'),
                    selected: isset($selected[$val]),
                    label: Rows::localized($row, 'facet_label'),
                );
            }
        } else {
            $builder->whereNotNull("fi.{$column}")
                ->selectRaw("fi.{$column} as facet_value, count(distinct p.id) as facet_count")
                ->groupBy("fi.{$column}")
                ->orderByDesc('facet_count')
                ->orderBy("fi.{$column}")
                ->limit($request->maxValues);

            foreach ($executeWithCategoryCte($builder, $query->category) as $row) {
                $val = $this->formatFacetValue($definition, get_object_vars($row)['facet_value'] ?? null);
                $values[] = new FacetValueCount(
                    value: $val,
                    count: Rows::int($row, 'facet_count'),
                    selected: isset($selected[$val]),
                );
            }

            if ($column === 'num' || $column === 'day') {
                $boundsBuilder = $makeBase()->whereNotNull("fi.{$column}");
                $minExpr = $column === 'num' && ! $isPg ? 'min(cast(fi.num as numeric))' : "min(fi.{$column})";
                $maxExpr = $column === 'num' && ! $isPg ? 'max(cast(fi.num as numeric))' : "max(fi.{$column})";
                $boundsBuilder->selectRaw("{$minExpr} as min_val, {$maxExpr} as max_val");

                $boundRow = $executeWithCategoryCte($boundsBuilder, $query->category)[0] ?? null;

                if (is_object($boundRow)) {
                    $rawMin = get_object_vars($boundRow)['min_val'] ?? null;
                    $rawMax = get_object_vars($boundRow)['max_val'] ?? null;

                    if ($rawMin !== null && $rawMin !== '') {
                        $min = $this->formatFacetValue($definition, $rawMin);
                    }

                    if ($rawMax !== null && $rawMax !== '') {
                        $max = $this->formatFacetValue($definition, $rawMax);
                    }
                }
            }
        }

        usort($values, static function (FacetValueCount $a, FacetValueCount $b): int {
            $countCmp = $b->count <=> $a->count;

            return $countCmp !== 0 ? $countCmp : strcmp($a->value, $b->value);
        });

        return new FacetDistribution(
            code: $request->code,
            kind: FacetKind::Attribute,
            disjunctive: $request->disjunctive,
            values: $values,
            min: $min,
            max: $max,
        );
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, string> option code => option id
     */
    private function loadOptionIds(ConnectionInterface $db, array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $rows = $db->table($this->tables->table('options'))
            ->whereIn('code', $codes)
            ->select('id', 'code')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[Rows::string($row, 'code')] = Rows::string($row, 'id');
        }

        return $map;
    }

    /**
     * @param  list<AttributeFilter|VariantFilter>  $filters
     * @return array<string, true>
     */
    private function variantFilteredAxes(array $filters): array
    {
        $axes = [];

        foreach ($filters as $filter) {
            if ($filter instanceof VariantFilter) {
                foreach (array_keys($filter->axes) as $axis) {
                    $axes[$axis] = true;
                }
            }
        }

        return $axes;
    }

    /**
     * @param  list<AttributeFilter|VariantFilter>  $filters
     * @return array<string, true>
     */
    private function selectedOptionValues(array $filters, string $optionCode): array
    {
        $selected = [];

        foreach ($filters as $filter) {
            if ($filter instanceof VariantFilter && isset($filter->axes[$optionCode])) {
                $selected[$filter->axes[$optionCode]] = true;
            }
        }

        return $selected;
    }

    /**
     * @param  list<AttributeFilter|VariantFilter>  $filters
     * @return array<string, true>
     */
    private function selectedAttributeValues(array $filters, StoredAttribute $definition): array
    {
        $selected = [];
        $type = $this->contributions->has(AttributeType::KIND, $definition->type)
            ? $this->contributions->get(AttributeType::KIND, $definition->type, AttributeType::class)
            : null;

        if ($type === null) {
            return [];
        }

        $choiceById = [];

        foreach ($definition->definition->choices as $choice) {
            $choiceById[$choice->id->value] = $choice->code;
        }

        foreach ($filters as $filter) {
            if (! $filter instanceof AttributeFilter || $filter->attribute !== $definition->definition->code) {
                continue;
            }

            if ($filter->operator !== FilterOperator::Equals && $filter->operator !== FilterOperator::In) {
                continue;
            }

            foreach ($filter->values as $input) {
                foreach ($this->filters->normalizeFacts($type, $definition, $input) as $fact) {
                    $value = match (true) {
                        $fact->choice !== null => $choiceById[$fact->choice->value] ?? null,
                        $fact->number !== null => $this->formatFacetValue($definition, $fact->number),
                        $fact->flag !== null => $fact->flag ? 'true' : 'false',
                        $fact->day !== null => $fact->day,
                        default => $fact->term,
                    };

                    if ($value !== null) {
                        $selected[$value] = true;
                    }
                }
            }
        }

        return $selected;
    }

    private function formatFacetValue(StoredAttribute $definition, mixed $raw): string
    {
        if ($definition->type === 'boolean') {
            $bool = match (true) {
                is_bool($raw) => $raw,
                is_int($raw) => $raw !== 0,
                is_string($raw) => in_array(strtolower($raw), ['1', 't', 'true'], true),
                default => false,
            };

            return $bool ? 'true' : 'false';
        }

        $text = is_scalar($raw) ? (string) $raw : '';

        if ($definition->type === 'integer') {
            return BigDecimal::of($text)->toScale(0)->__toString();
        }

        if ($definition->type === 'decimal' || $definition->type === 'measure') {
            $scale = $definition->definition->config['scale'] ?? null;

            return is_int($scale) && $scale >= 0
                ? BigDecimal::of($text)->toScale($scale)->__toString()
                : BigDecimal::of($text)->strippedOfTrailingZeros()->__toString();
        }

        return $text;
    }

    /** @return 'choice_id'|'num'|'flag'|'day'|'term' */
    private static function indexColumnForType(string $type): string
    {
        return match ($type) {
            'enum', 'multi_enum' => 'choice_id',
            'integer', 'decimal', 'measure' => 'num',
            'boolean' => 'flag',
            'date' => 'day',
            default => 'term',
        };
    }
}
