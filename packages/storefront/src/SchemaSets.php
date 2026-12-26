<?php

declare(strict_types=1);

namespace FlexStore\Storefront;

use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SchemaSets implements SchemaSetProvider
{
    private const int VERSION = 2;

    /** Storefront is already in the W1 base. Extend its existing set before composing the other modules. */
    public static function extend(array $map, array $card): array
    {
        $catalog = SchemaCatalogSnapshot::core($map, 'store');
        $delta = SchemaCatalogSnapshot::pinned($card['catalogDelta'] ?? [], $card['deltaDigest'] ?? null);
        $app = &$map['profiles']['store']['connections']['app'];
        $set = &$map['profiles']['store']['sets']['flexcms/storefront:tenant'];
        $migration = $card['migration'] ?? [];
        $name = '2026_12_18_000400_create_str_catalog_links';
        if ($set['version'] !== 1 || $set['package'] !== 'flexcms/storefront'
            || $delta->schemaTables() !== ['str_catalog_links', 'str_catalog_requests']
            || ($migration['migration'] ?? null) !== $name || ($migration['tables'] ?? null) !== $delta->schemaTables()
            || isset($app['migrationHashes'][$name]) || ! is_string($migration['sha256'] ?? null)
            || ! hash_equals($migration['sha256'], hash_file('sha256', dirname(__DIR__).'/database/migrations/'.$name.'.php'))) {
            throw new SchemaPlanException('set_metadata_mismatch', 'Invalid Storefront expansion.');
        }
        $merged = $catalog->compose(['flexcms/storefront' => $delta]);
        $set['version'] = self::VERSION;
        $set['deltaDigest'] = $delta->catalogDigest;
        $set['migrations'][] = $migration;
        $app['migrationHashes'][$name] = $migration['sha256'];
        $app['expectedCatalog'] = $merged->catalogDigest;
        $map['catalogBaselines'][$merged->catalogDigest] = $merged->normalizedStructure();

        return $map;
    }

    public function sets(): array
    {
        return [new SchemaSet('flexcms/storefront', 'tenant', SchemaScope::Tenant,
            dirname(__DIR__).'/database/migrations', self::VERSION, ['pgsql'], SchemaLifecycle::Module)];
    }
}
