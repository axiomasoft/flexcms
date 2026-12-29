<?php

declare(strict_types=1);

namespace Commerz\Catalog\Variants\Internal;

use Commerz\Catalog\Attributes\Enums\AttributeStatus;
use Commerz\Catalog\Common\Internal\Documents;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\Variants\Data\Dimensions;
use Commerz\Catalog\Variants\Data\VariantId;
use Commerz\Catalog\Variants\Data\VariantView;
use Commerz\Catalog\Variants\Enums\VariantStatus;
use Commerz\Identity\SellableRef;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Packman\Attributes\Internal;

/**
 * Hydrates catalog variant rows into immutable `VariantView` DTOs with chunked option-axis loading and retired-attribute filtering.
 */
#[Internal]
final readonly class VariantRowHydrator
{
    private const int LOOKUP_CHUNK = 500;

    /**
     * @param  list<object>  $rows
     * @return list<VariantView>
     */
    public static function hydrateAll(ConnectionInterface $db, TableNames $tables, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (object $row): string => Rows::string($row, 'id'), $rows);
        $documents = [];
        $codes = [];

        foreach ($rows as $row) {
            $document = Documents::decode(Rows::string($row, 'attributes'));
            $documents[Rows::string($row, 'id')] = $document;
            array_push($codes, ...array_map(strval(...), array_keys($document)));
        }

        $retired = self::retired($db, $tables, $codes);
        $axes = [];

        foreach (array_chunk($ids, self::LOOKUP_CHUNK) as $chunk) {
            $axisRows = $db->table($tables->table('variant_option_values').' as v')
                ->join($tables->table('product_options').' as p', static function (JoinClause $join): void {
                    $join->on('p.product_id', '=', 'v.product_id')->on('p.option_id', '=', 'v.option_id');
                })
                ->join($tables->table('options').' as o', 'o.id', '=', 'v.option_id')
                ->join($tables->table('option_values').' as ov', 'ov.id', '=', 'v.option_value_id')
                ->whereIn('v.variant_id', $chunk)
                ->orderBy('p.position')
                ->select('v.variant_id', 'o.code as option', 'ov.code as value')
                ->get();

            foreach ($axisRows as $axis) {
                $axes[Rows::string($axis, 'variant_id')][Rows::string($axis, 'option')] = Rows::string($axis, 'value');
            }
        }

        return array_map(static function (object $row) use ($documents, $retired, $axes): VariantView {
            $id = Rows::string($row, 'id');
            $attributes = array_diff_key($documents[$id], $retired);
            ksort($attributes, SORT_STRING);
            $length = Rows::nullableInt($row, 'length_mm');
            $width = Rows::nullableInt($row, 'width_mm');
            $height = Rows::nullableInt($row, 'height_mm');

            return new VariantView(
                new VariantId($id),
                new ProductId(Rows::string($row, 'product_id')),
                Rows::string($row, 'sku'),
                Rows::nullableString($row, 'barcode'),
                $axes[$id] ?? [],
                VariantStatus::from(Rows::string($row, 'status')),
                Rows::int($row, 'position'),
                $attributes,
                Rows::nullableString($row, 'tax_class'),
                Rows::nullableInt($row, 'weight_grams'),
                $length === null || $width === null || $height === null ? null : new Dimensions($length, $width, $height),
                SellableRef::of('variant', $id),
                Rows::date($row, 'created_at'),
                Rows::date($row, 'updated_at'),
            );
        }, $rows);
    }

    /**
     * @param  list<string>  $codes
     * @return array<array-key, true> retired code => true
     */
    private static function retired(ConnectionInterface $db, TableNames $tables, array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $retired = $db->table($tables->table('attributes'))
            ->whereIn('code', array_values(array_unique($codes)))
            ->where('status', AttributeStatus::Retired->value)
            ->pluck('code')
            ->all();

        return array_fill_keys(array_filter($retired, is_string(...)), true);
    }
}
