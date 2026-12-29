<?php

declare(strict_types=1);

namespace Commerz\Catalog\Search\Internal;

use Commerz\Catalog\Attributes\Enums\AttributeStatus;
use Commerz\Catalog\Common\Internal\Documents;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\Products\Data\ProductView;
use Commerz\Catalog\Products\Enums\ProductStatus;
use Commerz\Catalog\ProductTypes\Data\ProductTypeId;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;

/**
 * Hydrates `ProductView` DTOs for `PgCatalogSearch`, stripping retired attributes and loading ordered option axes.
 */
#[Internal]
final readonly class SearchProductHydrator
{
    public function __construct(
        private TableNames $tables,
    ) {}

    /**
     * @param  list<object>  $rows
     * @return list<ProductView>
     */
    public function hydrate(ConnectionInterface $db, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $documents = [];
        $codes = [];

        foreach ($rows as $row) {
            $document = Documents::decode(Rows::string($row, 'attributes'));
            $documents[Rows::string($row, 'id')] = $document;
            array_push($codes, ...array_map(strval(...), array_keys($document)));
        }

        $retired = [];

        if ($codes !== []) {
            $retiredCodes = $db->table($this->tables->table('attributes'))
                ->whereIn('code', array_values(array_unique($codes)))
                ->where('status', AttributeStatus::Retired->value)
                ->pluck('code')
                ->all();
            $retired = array_fill_keys(array_filter($retiredCodes, is_string(...)), true);
        }

        $axes = [];
        $axisRows = $db->table($this->tables->table('product_options').' as po')
            ->join($this->tables->table('options').' as o', 'o.id', '=', 'po.option_id')
            ->whereIn('po.product_id', array_keys($documents))
            ->orderBy('po.position')
            ->select('po.product_id', 'o.code')
            ->get();

        foreach ($axisRows as $axis) {
            $axes[Rows::string($axis, 'product_id')][] = Rows::string($axis, 'code');
        }

        return array_map(static function (object $row) use ($documents, $retired, $axes): ProductView {
            $id = Rows::string($row, 'id');
            $attributes = array_diff_key($documents[$id], $retired);
            ksort($attributes, SORT_STRING);

            return new ProductView(
                new ProductId($id),
                new ProductTypeId(Rows::string($row, 'product_type_id')),
                Rows::string($row, 'handle'),
                Rows::localized($row, 'name'),
                Rows::nullableString($row, 'description') === null ? null : Rows::localized($row, 'description'),
                ProductStatus::from(Rows::string($row, 'status')),
                $attributes,
                $axes[$id] ?? [],
                Rows::date($row, 'created_at'),
                Rows::date($row, 'updated_at'),
            );
        }, $rows);
    }
}
