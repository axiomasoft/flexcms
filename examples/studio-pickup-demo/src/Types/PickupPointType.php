<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Types;

use Examples\PickupDemo\Queries\ListPickupPoints;
use Examples\PickupDemo\Queries\PreparePointSnapshot;
use InvalidArgumentException;

/**
 * Single source of truth in Git for the `studio.pickup-point` editorial structured type.
 * Produces normalized lock snapshots, additive migrations, Eloquent/form rules, and public projections
 * without connecting to a database or framework runtime.
 */
final class PickupPointType
{
    public const string PACKAGE = 'studio/pickup';

    public const string TABLE_PREFIX = 'cst';

    public const string TYPE_KEY = 'studio.pickup-point';

    public const string PRIMARY_TABLE = 'cst_pickup_points';

    public static function describe(int $version = 2): TypeDefinition
    {
        if (! in_array($version, [1, 2], true)) {
            throw new InvalidArgumentException("Unsupported PickupPointType version: {$version}");
        }

        $fields = [
            Field::text(id: 'pickup.title', column: 'title', max: 120)
                ->label('Название')
                ->notNull()
                ->requiredOnCreate()
                ->exposeAs('title')
                ->check('valid', "id <> '' AND version > 0 AND btrim(title) <> '' AND (hours_text IS NULL OR btrim(hours_text) <> '')")
                ->sinceVersion(1),
            Field::text(id: 'pickup.address', column: 'address', max: 512)
                ->label('Редакционный адрес')
                ->nullable()
                ->exposeAs('address')
                ->sinceVersion(1),
            Field::reference(id: 'pickup.city', column: 'city_id', targetTable: 'cst_cities', max: 96)
                ->label('Город')
                ->notNull()
                ->requiredOnCreate()
                ->collation('C')
                ->exposeAs('cityId')
                ->sinceVersion(1),
            Field::text(id: 'pickup.hours_text', column: 'hours_text', max: 512)
                ->label('Часы работы')
                ->nullable()
                ->exposeAs('hoursText')
                ->sinceVersion(1),
            Field::compositeRef(
                id: 'pickup.external_ref',
                columns: ['provider', 'point_code'],
                meta: [
                    'columnSpecs' => [
                        'provider' => ['type' => 'varchar', 'max' => 64, 'nullable' => true, 'pattern' => '^[a-z0-9][a-z0-9_.-]{0,63}$'],
                        'point_code' => ['type' => 'varchar', 'max' => 191, 'nullable' => true, 'pattern' => '^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,190}$'],
                    ],
                    'pairMode' => 'all_or_none',
                    'mutuallyExclusiveWith' => ['pickup.address'],
                ],
            )
                ->label('Внешняя ссылка точки')
                ->nullable()
                ->exposeAs('pickupRef')
                ->check(
                    'destination',
                    "(provider IS NULL AND point_code IS NULL AND address IS NOT NULL AND btrim(address) <> '') "
                    .'OR (provider IS NOT NULL AND point_code IS NOT NULL AND address IS NULL '
                    ."AND provider COLLATE \"C\" ~ '^[a-z0-9][a-z0-9_.-]{0,63}$' "
                    ."AND point_code COLLATE \"C\" ~ '^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,190}$')",
                )
                ->sinceVersion(1),
            Field::orderedList(
                id: 'pickup.photos',
                childTable: 'cst_pickup_photos',
                columns: ['position', 'file_ref', 'alt', 'decorative'],
                meta: [
                    'orderColumn' => 'position',
                    'foreignKey' => ['installation_id', 'site_id', 'point_id', 'locale'],
                    'uniquePosition' => true,
                    'decorativeRequiresEmptyAlt' => true,
                ],
            )
                ->label('Фотографии')
                ->exposeAs('photos')
                ->check(
                    'presentation',
                    "position > 0 AND ((decorative AND alt = '') OR (NOT decorative AND btrim(alt) <> ''))",
                )
                ->sinceVersion(1),
        ];

        if ($version >= 2) {
            $fields[] = Field::text(id: 'pickup.district', column: 'district', max: 120)
                ->label('Район')
                ->requiredOnCreate()
                ->nullableDuringTransition()
                ->exposeAs('district')
                ->check('district', "district IS NULL OR btrim(district) <> ''")
                ->sinceVersion(2);
        }

        return new TypeDefinition(
            typeKey: self::TYPE_KEY,
            package: self::PACKAGE,
            tablePrefix: self::TABLE_PREFIX,
            primaryTable: self::PRIMARY_TABLE,
            schemaVersion: $version,
            fields: $fields,
            tables: [
                'cst_cities',
                'cst_pickup_points',
                'cst_pickup_photos',
            ],
            indexes: [
                [
                    'name' => 'cst_pickup_points_installation_id_site_id_locale_city_id_id_ix',
                    'table' => 'cst_pickup_points',
                    'columns' => ['installation_id', 'site_id', 'locale', 'city_id', 'id'],
                ],
                [
                    'name' => 'cst_pickup_photos_installation_id_site_id_file_ref_ix',
                    'table' => 'cst_pickup_photos',
                    'columns' => ['installation_id', 'site_id', 'file_ref'],
                ],
            ],
            constraints: [
                [
                    'table' => 'cst_cities',
                    'name' => 'cst_cities_valid_ck',
                    'kind' => 'check',
                    'expression' => "id <> '' AND locale <> '' AND btrim(title) <> '' AND version > 0",
                ],
                [
                    'table' => 'cst_pickup_points',
                    'name' => 'cst_pickup_points_valid_ck',
                    'kind' => 'check',
                    'expression' => "id <> '' AND version > 0 AND btrim(title) <> '' AND (hours_text IS NULL OR btrim(hours_text) <> '')",
                ],
                [
                    'table' => 'cst_pickup_points',
                    'name' => 'cst_pickup_points_destination_ck',
                    'kind' => 'check',
                    'expression' => "(provider IS NULL AND point_code IS NULL AND address IS NOT NULL AND btrim(address) <> '') "
                        .'OR (provider IS NOT NULL AND point_code IS NOT NULL AND address IS NULL '
                        ."AND provider COLLATE \"C\" ~ '^[a-z0-9][a-z0-9_.-]{0,63}$' "
                        ."AND point_code COLLATE \"C\" ~ '^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,190}$')",
                ],
                [
                    'table' => 'cst_pickup_photos',
                    'name' => 'cst_pickup_photos_presentation_ck',
                    'kind' => 'check',
                    'expression' => "position > 0 AND ((decorative AND alt = '') OR (NOT decorative AND btrim(alt) <> ''))",
                ],
            ],
            views: [
                [
                    'view' => 'studio.pickup-points',
                    'kind' => 'block',
                    'variants' => ['default', 'compact'],
                    'requiredFields' => ['id', 'title', 'address'],
                    'optionalFields' => ['district', 'hoursText', 'pickupRef', 'photos', 'cityId'],
                ],
                [
                    'view' => ListPickupPoints::class,
                    'kind' => 'query',
                    'variants' => ['public', 'editorial'],
                    'requiredFields' => ['id', 'title', 'cityId'],
                    'optionalFields' => ['address', 'pickupRef', 'hoursText', 'photos', 'district'],
                ],
                [
                    'view' => PreparePointSnapshot::class,
                    'kind' => 'snapshot',
                    'variants' => ['v1', 'v2'],
                    'requiredFields' => ['id', 'version', 'title', 'cityId'],
                    'optionalFields' => ['address', 'hoursText', 'pickupRef', 'photos', 'district'],
                ],
            ],
        );
    }

    public static function describeV1(): TypeDefinition
    {
        return self::describe(1);
    }

    public static function describeV2(): TypeDefinition
    {
        return self::describe(2);
    }

    /**
     * Array representation matching plan/specs/ddl/classes.md.
     *
     * @return array<string, mixed>
     */
    public function describeArray(int $version = 2): array
    {
        return self::describe($version)->toArray();
    }
}
