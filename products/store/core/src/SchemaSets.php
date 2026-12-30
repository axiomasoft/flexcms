<?php

declare(strict_types=1);

namespace FlexStore\Core;

use FlexCMS\Schema\Data\SchemaCatalogSnapshot;
use FlexCMS\Schema\Exceptions\SchemaPlanException;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SchemaSets implements SchemaSetProvider
{
    public const string SET_ID = 'flexstore/store:tenant';

    public const int VERSION = 2;

    /**
     * Store core extends the W1 base schema set before composing the remaining modules.
     *
     * @param  array<string, mixed>  $map
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    public static function extend(array $map, array $card): array
    {
        $catalog = SchemaCatalogSnapshot::core($map, 'store');
        $rawDelta = is_array($card['catalogDelta'] ?? null) ? $card['catalogDelta'] : [];
        /** @var array<string, mixed> $catalogDelta */
        $catalogDelta = $rawDelta;
        $deltaDigest = is_string($card['deltaDigest'] ?? null) ? $card['deltaDigest'] : null;
        $delta = SchemaCatalogSnapshot::pinned($catalogDelta, $deltaDigest);
        $migration = is_array($card['migration'] ?? null) ? $card['migration'] : [];
        $name = '2026_12_18_000400_create_str_catalog_links';
        $fileHash = hash_file('sha256', __DIR__.'/../database/migrations/'.$name.'.php');
        if (! is_array($map['profiles'] ?? null)
            || ! is_array($map['profiles']['store'] ?? null)
            || ! is_array($map['profiles']['store']['connections'] ?? null)
            || ! is_array($map['profiles']['store']['connections']['app'] ?? null)
            || ! is_array($map['profiles']['store']['sets'] ?? null)
            || ! is_array($map['profiles']['store']['sets']['flexstore/storefront:tenant'] ?? null)) {
            throw new SchemaPlanException('set_metadata_mismatch', 'Invalid Store schema expansion.');
        }
        $app = &$map['profiles']['store']['connections']['app'];
        $set = &$map['profiles']['store']['sets']['flexstore/storefront:tenant'];
        $migrationHashes = is_array($app['migrationHashes'] ?? null) ? $app['migrationHashes'] : [];
        $migrations = is_array($set['migrations'] ?? null) ? $set['migrations'] : [];
        if (($set['version'] ?? null) !== 1 || ($set['package'] ?? null) !== 'flexstore/storefront'
            || $delta->schemaTables() !== ['str_catalog_links', 'str_catalog_requests']
            || ($migration['migration'] ?? null) !== $name || ($migration['tables'] ?? null) !== $delta->schemaTables()
            || isset($migrationHashes[$name]) || ! is_string($migration['sha256'] ?? null)
            || ! is_string($fileHash) || ! hash_equals($migration['sha256'], $fileHash)) {
            throw new SchemaPlanException('set_metadata_mismatch', 'Invalid Store schema expansion.');
        }
        $merged = $catalog->compose(['flexstore/storefront' => $delta]);
        $set['version'] = self::VERSION;
        $set['deltaDigest'] = $delta->catalogDigest;
        $migrations[] = $migration;
        $set['migrations'] = $migrations;
        $migrationHashes[$name] = $migration['sha256'];
        $app['migrationHashes'] = $migrationHashes;
        $app['expectedCatalog'] = $merged->catalogDigest;
        $baselines = is_array($map['catalogBaselines'] ?? null) ? $map['catalogBaselines'] : [];
        $baselines[$merged->catalogDigest] = $merged->normalizedStructure();
        $map['catalogBaselines'] = $baselines;

        return $map;
    }

    public function sets(): array
    {
        return [
            new SchemaSet(
                package: 'flexstore/store',
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: __DIR__.'/../database/migrations',
                version: self::VERSION,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['axiomasoft/commerz-sales:commerz-sales'],
            ),
        ];
    }
}
