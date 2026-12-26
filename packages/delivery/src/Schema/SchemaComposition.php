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

    /** @var array<string, class-string> */
    public const array PROVIDERS = [
        'flexcms/content' => 'FlexCMS\\'.'Content\\Internal\\SchemaSets',
        'flexcms/extensions' => 'FlexCMS\\'.'Extensions\\SchemaSets',
        'flexcms/forms' => 'FlexCMS\\'.'Forms\\SchemaSets',
        'flexcms/media-publication' => 'FlexCMS\\'.'MediaPublication\\Internal\\SchemaSets',
        'flexcms/publication' => 'FlexCMS\\'.'Publication\\Internal\\SchemaSets',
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
            $module = new $moduleClass;
            if (method_exists($module, 'schemaSetProviders')) {
                $providers = $module->schemaSetProviders();
                if (is_array($providers)) {
                    $result = [];
                    foreach ($providers as $provider) {
                        if (is_string($provider) && class_exists($provider)) {
                            $result[] = $provider;
                        }
                    }

                    return $result;
                }
            }
        }
        throw new SchemaPlanException('unknown_owner', "Unable to resolve schema set providers for '{$owner}'.");
    }

    public static function directory(string $owner): string
    {
        if (! isset(self::DIRECTORIES[$owner])) {
            throw new SchemaPlanException('unknown_owner', "Unknown local schema owner '{$owner}'.");
        }

        return self::DIRECTORIES[$owner];
    }

    /**
     * @param  array<string, mixed>  $map
     * @param  array<string, int>  $versions  package => enabled release
     * @return array<string, mixed>
     */
    public static function build(array $map, string $profile, string $root, array $versions): array
    {
        $core = SchemaCatalogSnapshot::core($map, $profile);
        /** @var array<string, array<string, mixed>> $profiles */
        $profiles = is_array($map['profiles'] ?? null) ? $map['profiles'] : [];
        $spec = $profiles[$profile] ?? [];
        /** @var array<string, array<string, mixed>> $connections */
        $connections = is_array($spec['connections'] ?? null) ? $spec['connections'] : [];
        $app = $connections['app'] ?? [];
        /** @var array<string, string> $ownerPrefixes */
        $ownerPrefixes = is_array($spec['ownerPrefixes'] ?? null) ? $spec['ownerPrefixes'] : [];
        /** @var array<string, list<string>> $packageTablePrefixes */
        $packageTablePrefixes = is_array($spec['packageTablePrefixes'] ?? null) ? $spec['packageTablePrefixes'] : [];
        /** @var array<string, array<string, mixed>> $sets */
        $sets = is_array($spec['sets'] ?? null) ? $spec['sets'] : [];
        /** @var array<string, array<string, mixed>> $schemaModules */
        $schemaModules = is_array($spec['schemaModules'] ?? null) ? $spec['schemaModules'] : [];
        /** @var list<string> $allowedSetIds */
        $allowedSetIds = is_array($app['allowedSetIds'] ?? null) ? $app['allowedSetIds'] : [];
        /** @var array<string, string> $migrationHashes */
        $migrationHashes = is_array($app['migrationHashes'] ?? null) ? $app['migrationHashes'] : [];
        /** @var array<string, array<string, mixed>> $catalogBaselines */
        $catalogBaselines = is_array($map['catalogBaselines'] ?? null) ? $map['catalogBaselines'] : [];
        $deltas = [];
        ksort($versions, SORT_STRING);
        foreach ($versions as $owner => $version) {
            $directory = $root.'/'.self::directory($owner);
            $rawSet = self::read($directory.'/schema-map.json');
            if (isset($rawSet['releases']) && is_array($rawSet['releases'])) {
                $releaseKey = 'v'.$version;
                $release = $rawSet['releases'][$releaseKey] ?? null;
                if (! is_array($release)) {
                    throw new SchemaPlanException('set_metadata_mismatch', "Missing release '{$releaseKey}' for '{$owner}'.");
                }
                $prefix = is_string($rawSet['tablePrefix'] ?? null) ? $rawSet['tablePrefix'] : '';
                $rawDelta = $release['catalogDelta'] ?? $release['studioCatalogDelta'] ?? $release['contentCatalogDelta'] ?? [];
                /** @var array<string, mixed> $deltaData */
                $deltaData = is_array($rawDelta) ? $rawDelta : [];
                $delta = SchemaCatalogSnapshot::pinned($deltaData, $release['deltaDigest'] ?? null);
                $prereqs = $owner === 'flexcms/content'
                    ? ['axiomasoft/packman-modules:tenant', 'flexcms/sites:tenant']
                    : ['axiomasoft/packman-modules:tenant'];
                $set = [
                    'id' => is_string($rawSet['setId'] ?? null) ? $rawSet['setId'] : ($owner.':tenant'),
                    'package' => is_string($rawSet['package'] ?? null) ? $rawSet['package'] : $owner,
                    'name' => 'tenant',
                    'version' => $version,
                    'scope' => 'tenant',
                    'lifecycle' => 'module',
                    'connection' => 'app',
                    'drivers' => ['pgsql'],
                    'requires' => [],
                    'prerequisiteSets' => $prereqs,
                    'migrations' => is_array($release['migrations'] ?? null) ? array_values($release['migrations']) : [],
                ];
            } else {
                // W1 consumers require an exact key set in the migration manifest.
                $set = $rawSet;
                $card = self::read($directory.'/schema-delta.json');
                $prefix = is_string($card['tablePrefix'] ?? null) ? $card['tablePrefix'] : '';
                /** @var array<string, mixed> $cardDelta */
                $cardDelta = is_array($card['catalogDelta'] ?? null) ? $card['catalogDelta'] : [];
                $delta = SchemaCatalogSnapshot::pinned($cardDelta, $card['deltaDigest'] ?? null);
            }

            $id = $owner.':tenant';
            $setMigrations = $set['migrations'] ?? null;
            if (($set['id'] ?? null) !== $id || ($set['package'] ?? null) !== $owner
                || ($set['version'] ?? null) !== $version || ($set['connection'] ?? null) !== 'app'
                || ($set['lifecycle'] ?? null) !== 'module' || ($set['scope'] ?? null) !== 'tenant'
                || ($set['name'] ?? null) !== 'tenant' || ($set['drivers'] ?? null) !== ['pgsql']
                || ($set['requires'] ?? null) !== [] || ! is_array($set['prerequisiteSets'] ?? null)
                || ! is_array($setMigrations) || $setMigrations === []
                || isset($sets[$id]) || in_array($id, $allowedSetIds, true)) {
                throw new SchemaPlanException('set_metadata_mismatch', "Invalid or duplicate module '{$id}'.");
            }
            if (preg_match('/^[a-z]{2,3}$/D', $prefix) !== 1
                || ($ownerPrefixes[$owner] ?? $prefix) !== $prefix
                || ($packageTablePrefixes[$owner] ?? [$prefix.'_']) !== [$prefix.'_']) {
                throw new SchemaPlanException('prefix_conflict', "Invalid prefix for '{$owner}'.");
            }
            foreach ($packageTablePrefixes as $package => $prefixes) {
                if ($owner !== $package && in_array($prefix.'_', $prefixes, true)) {
                    throw new SchemaPlanException('prefix_conflict', "Prefix '{$prefix}' already belongs to '{$package}'.");
                }
            }
            foreach ($setMigrations as $migration) {
                $name = is_array($migration) && is_string($migration['migration'] ?? null) ? $migration['migration'] : '';
                $hash = is_array($migration) && is_string($migration['sha256'] ?? null) ? $migration['sha256'] : '';
                if ($name === '' || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1 || isset($migrationHashes[$name])) {
                    throw new SchemaPlanException('migration_hash_mismatch', "Invalid or duplicate migration pin '{$name}'.");
                }
                $migrationHashes[$name] = $hash;
            }
            $ownerPrefixes[$owner] = $prefix;
            $packageTablePrefixes[$owner] = [$prefix.'_'];
            $sets[$id] = $set;
            $allowedSetIds[] = $id;
            $deltas[$owner] = $delta;
            $schemaModules[$owner] = [
                'version' => $version,
                'deltaDigest' => $delta->catalogDigest,
                'files' => self::filePins($root, $owner),
            ];
        }

        $catalog = $core->compose($deltas);
        foreach ($deltas as $owner => $delta) {
            $id = $owner.':tenant';
            foreach ($delta->schemaTables() as $table) {
                if (! str_starts_with($table, $ownerPrefixes[$owner].'_')) {
                    throw new SchemaPlanException('foreign_prefix', "Foreign table '{$table}' in '{$id}'.");
                }
            }
            $prereqList = is_array($sets[$id]['prerequisiteSets'] ?? null) ? $sets[$id]['prerequisiteSets'] : [];
            foreach ($prereqList as $required) {
                $reqStr = is_string($required) ? $required : '';
                if (! in_array($reqStr, $allowedSetIds, true)) {
                    throw new SchemaPlanException('missing_prerequisite', "Missing '{$reqStr}' required by '{$id}'.");
                }
            }
        }
        $app['allowedSetIds'] = $allowedSetIds;
        $app['migrationHashes'] = $migrationHashes;
        $app['coreBaseline'] = $core->catalogDigest;
        $app['expectedCatalog'] = $catalog->catalogDigest;
        $connections['app'] = $app;
        $spec['connections'] = $connections;
        $spec['ownerPrefixes'] = $ownerPrefixes;
        $spec['packageTablePrefixes'] = $packageTablePrefixes;
        $spec['sets'] = $sets;
        $spec['schemaModules'] = $schemaModules;
        $profiles[$profile] = $spec;
        $map['profiles'] = $profiles;
        $catalogBaselines[$catalog->catalogDigest] = $catalog->normalizedStructure();
        $map['catalogBaselines'] = $catalogBaselines;

        return $map;
    }

    /** @param array<string, array<string, mixed>> $modules */
    public static function verifyFiles(array $modules, string $root): void
    {
        foreach ($modules as $owner => $module) {
            $digest = is_string($module['deltaDigest'] ?? null) ? $module['deltaDigest'] : '';
            if (preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1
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
        if (! in_array($owner, ['flexcms/content', 'studio/pickup'], true)) {
            $files[] = 'schema-delta.json';
        }
        $pins = [];
        foreach ($files as $file) {
            $path = $directory.'/'.$file;
            if (! is_file($path) || ! is_string($pin = hash_file('sha256', $path))) {
                throw new SchemaPlanException('catalog_baseline_corrupt', "Missing map for '{$owner}'.");
            }
            $pins[$file] = $pin;
        }

        return $pins;
    }

    /** @return array<string, mixed> */
    private static function read(string $path): array
    {
        if (! is_file($path)) {
            throw new SchemaPlanException('catalog_baseline_missing', "Missing package map '{$path}'.");
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new SchemaPlanException('catalog_baseline_missing', "Unable to read package map '{$path}'.");
        }
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new SchemaPlanException('catalog_baseline_corrupt', "Invalid JSON object in '{$path}'.");
        }
        /** @var array<string, mixed> $data */

        return $data;
    }
}
