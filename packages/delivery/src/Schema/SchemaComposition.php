<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;

/** Compiles package-owned pins into the existing, self-contained Delivery release map. */
final class SchemaComposition
{
    public const array CURRENT = [
        'flexcms/content' => 1,
        'flexcms/extensions' => 1,
        'flexcms/forms' => 1,
        'flexcms/media-publication' => 1,
        'flexcms/publication' => 1,
        'studio/pickup' => 2,
    ];

    public const array PROVIDERS = [
        'flexcms/content' => \FlexCMS\Content\Internal\SchemaSets::class,
        'flexcms/extensions' => \FlexCMS\Extensions\SchemaSets::class,
        'flexcms/forms' => \FlexCMS\Forms\SchemaSets::class,
        'flexcms/media-publication' => \FlexCMS\MediaPublication\Internal\SchemaSets::class,
        'flexcms/publication' => \FlexCMS\Publication\Internal\SchemaSets::class,
    ];

    /** @var array<string, string> */
    public const array DIRECTORIES = [
        'flexcms/content' => 'packages/content',
        'flexcms/extensions' => 'packages/extensions',
        'flexcms/forms' => 'packages/forms',
        'flexcms/media-publication' => 'packages/media-publication',
        'flexcms/publication' => 'packages/publication',
        'studio/pickup' => 'packages/studio-pickup',
    ];

    /** @return list<class-string> */
    public static function providersFor(string $owner, string $root): array
    {
        if (isset(self::PROVIDERS[$owner])) {
            return [self::PROVIDERS[$owner]];
        }
        $path = rtrim($root, '/').'/'.self::directory($owner).'/schema-map.json';
        $data = self::read($path);
        $moduleClass = $data['module'] ?? null;
        if (is_string($moduleClass) && class_exists($moduleClass)) {
            $module = new $moduleClass();
            if (method_exists($module, 'schemaSetProviders')) {
                return array_values($module->schemaSetProviders());
            }
        }
        throw new SchemaPlanException('unknown_owner', "Unable to resolve schema set providers for '{$owner}'.");
    }

    public static function directory(string $owner): string
    {
        if (!isset(self::DIRECTORIES[$owner])) {
            throw new SchemaPlanException('unknown_owner', "Unknown local schema owner '{$owner}'.");
        }

        return self::DIRECTORIES[$owner];
    }

    /** @param array<string,int> $versions package => enabled release */
    public static function build(array $map, string $profile, string $root, array $versions): array
    {
        $core = SchemaCatalogSnapshot::core($map, $profile);
        $spec = &$map['profiles'][$profile];
        $app = &$spec['connections']['app'];
        $deltas = [];
        ksort($versions, SORT_STRING);
        foreach ($versions as $owner => $version) {
            $directory = $root.'/'.self::directory($owner);
            $rawSet = self::read($directory.'/schema-map.json');
            if (isset($rawSet['releases']) && is_array($rawSet['releases'])) {
                $releaseKey = 'v'.$version;
                $release = $rawSet['releases'][$releaseKey] ?? null;
                if (!is_array($release)) {
                    throw new SchemaPlanException('set_metadata_mismatch', "Missing release '{$releaseKey}' for '{$owner}'.");
                }
                $prefix = (string) ($rawSet['tablePrefix'] ?? '');
                $deltaData = $release['catalogDelta'] ?? $release['studioCatalogDelta'] ?? $release['contentCatalogDelta'] ?? [];
                $delta = SchemaCatalogSnapshot::pinned($deltaData, $release['deltaDigest'] ?? null);
                $prereqs = $owner === 'flexcms/content'
                    ? ['axiomasoft/packman-modules:tenant', 'flexcms/sites:tenant']
                    : ['axiomasoft/packman-modules:tenant'];
                $set = [
                    'id' => (string) ($rawSet['setId'] ?? ($owner.':tenant')),
                    'package' => (string) ($rawSet['package'] ?? $owner),
                    'name' => 'tenant',
                    'version' => $version,
                    'scope' => 'tenant',
                    'lifecycle' => 'module',
                    'connection' => 'app',
                    'drivers' => ['pgsql'],
                    'requires' => [],
                    'prerequisiteSets' => $prereqs,
                    'migrations' => array_values($release['migrations'] ?? []),
                ];
            } else {
                // W1 consumers require an exact key set in the migration manifest.
                $set = $rawSet;
                $card = self::read($directory.'/schema-delta.json');
                $prefix = $card['tablePrefix'] ?? '';
                $delta = SchemaCatalogSnapshot::pinned($card['catalogDelta'] ?? [], $card['deltaDigest'] ?? null);
            }

            $id = $owner.':tenant';
            if (($set['id'] ?? null) !== $id || ($set['package'] ?? null) !== $owner
                || ($set['version'] ?? null) !== $version || ($set['connection'] ?? null) !== 'app'
                || ($set['lifecycle'] ?? null) !== 'module' || ($set['scope'] ?? null) !== 'tenant'
                || ($set['name'] ?? null) !== 'tenant' || ($set['drivers'] ?? null) !== ['pgsql']
                || ($set['requires'] ?? null) !== [] || !is_array($set['prerequisiteSets'] ?? null)
                || empty($set['migrations']) || isset($spec['sets'][$id]) || in_array($id, $app['allowedSetIds'], true)) {
                throw new SchemaPlanException('set_metadata_mismatch', "Invalid or duplicate module '{$id}'.");
            }
            if (!preg_match('/^[a-z]{2,3}$/D', $prefix)
                || ($spec['ownerPrefixes'][$owner] ?? $prefix) !== $prefix
                || ($spec['packageTablePrefixes'][$owner] ?? [$prefix.'_']) !== [$prefix.'_']) {
                throw new SchemaPlanException('prefix_conflict', "Invalid prefix for '{$owner}'.");
            }
            foreach ($spec['packageTablePrefixes'] as $package => $prefixes) {
                if ($owner !== $package && in_array($prefix.'_', $prefixes, true)) {
                    throw new SchemaPlanException('prefix_conflict', "Prefix '{$prefix}' already belongs to '{$package}'.");
                }
            }
            foreach ($set['migrations'] as $migration) {
                $name = $migration['migration'] ?? '';
                $hash = $migration['sha256'] ?? '';
                if ($name === '' || !preg_match('/^[a-f0-9]{64}$/D', $hash) || isset($app['migrationHashes'][$name])) {
                    throw new SchemaPlanException('migration_hash_mismatch', "Invalid or duplicate migration pin '{$name}'.");
                }
                $app['migrationHashes'][$name] = $hash;
            }
            $spec['ownerPrefixes'][$owner] = $prefix;
            $spec['packageTablePrefixes'][$owner] = [$prefix.'_'];
            $spec['sets'][$id] = $set;
            $app['allowedSetIds'][] = $id;
            $deltas[$owner] = $delta;
            $spec['schemaModules'][$owner] = [
                'version' => $version,
                'deltaDigest' => $delta->catalogDigest,
                'files' => self::filePins($root, $owner),
            ];
        }

        $catalog = $core->compose($deltas);
        foreach ($deltas as $owner => $delta) {
            $id = $owner.':tenant';
            foreach ($delta->schemaTables() as $table) {
                if (!str_starts_with($table, $spec['ownerPrefixes'][$owner].'_')) {
                    throw new SchemaPlanException('foreign_prefix', "Foreign table '{$table}' in '{$id}'.");
                }
            }
            foreach ($spec['sets'][$id]['prerequisiteSets'] as $required) {
                if (!in_array($required, $app['allowedSetIds'], true)) {
                    throw new SchemaPlanException('missing_prerequisite', "Missing '{$required}' required by '{$id}'.");
                }
            }
        }
        $app['coreBaseline'] = $core->catalogDigest;
        $app['expectedCatalog'] = $catalog->catalogDigest;
        $map['catalogBaselines'][$catalog->catalogDigest] = $catalog->normalizedStructure();

        return $map;
    }

    public static function verifyFiles(array $modules, string $root): void
    {
        foreach ($modules as $owner => $module) {
            if (!preg_match('/^[a-f0-9]{64}$/D', $module['deltaDigest'] ?? '')
                || ($module['files'] ?? null) !== self::filePins($root, $owner)) {
                throw new SchemaPlanException('catalog_baseline_corrupt', "Package map mismatch for '{$owner}'.");
            }
        }
    }

    /** @return array<string, string> */
    private static function filePins(string $root, string $owner): array
    {
        $directory = $root.'/'.self::directory($owner);
        $files = ['schema-map.json'];
        if (!in_array($owner, ['flexcms/content', 'studio/pickup'], true)) {
            $files[] = 'schema-delta.json';
        }
        $pins = [];
        foreach ($files as $file) {
            $path = $directory.'/'.$file;
            if (!is_file($path) || !is_string($pin = hash_file('sha256', $path))) {
                throw new SchemaPlanException('catalog_baseline_corrupt', "Missing map for '{$owner}'.");
            }
            $pins[$file] = $pin;
        }

        return $pins;
    }

    private static function read(string $path): array
    {
        if (!is_file($path)) {
            throw new SchemaPlanException('catalog_baseline_missing', "Missing package map '{$path}'.");
        }

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
