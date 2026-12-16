<?php

declare(strict_types=1);

namespace Studio\Pickup\Schema;

use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use Studio\Pickup\PickupModule;

/**
 * Loads the pinned Studio Pickup schema composition manifest (`packages/studio-pickup/schema-map.json`)
 * declaring provider registration, trusted root, pinned migration SHA-256 hashes, and pinned PG17
 * catalog baselines for v1 and v2 without hashing live migration files on the fly or replaying a scratch DB.
 */
final readonly class StudioSchemaManifest
{
    /** @param array<string, mixed> $data */
    private function __construct(
        private array $data,
        private string $repoRoot,
    ) {}

    public static function load(string $repoRoot, ?string $manifestPath = null): self
    {
        $path = $manifestPath ?? rtrim($repoRoot, '/').'/packages/studio-pickup/schema-map.json';
        if (! is_file($path)) {
            throw new SchemaPlanException('studio_schema_map_missing', "Studio schema map not found at '{$path}'.");
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new SchemaPlanException('studio_schema_map_unreadable', "Unable to read studio schema map '{$path}'.");
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SchemaPlanException('studio_schema_map_corrupt', "Invalid JSON in studio schema map '{$path}'.", previous: $e);
        }
        if (! is_array($decoded) || ! is_array($decoded['releases'] ?? null)) {
            throw new SchemaPlanException('studio_schema_map_corrupt', "Studio schema map '{$path}' missing releases block.");
        }

        return new self($decoded, rtrim($repoRoot, '/'));
    }

    /** @return class-string */
    public function providerClass(): string
    {
        /** @var class-string $cls */
        $cls = (string) ($this->data['provider'] ?? '');
        if ($cls === '') {
            throw new SchemaPlanException('studio_schema_map_corrupt', 'Studio schema map missing provider class.');
        }

        return $cls;
    }

    public function setId(): string
    {
        return (string) ($this->data['setId'] ?? PickupModule::SET_ID);
    }

    public function package(): string
    {
        return (string) ($this->data['package'] ?? PickupModule::PACKAGE);
    }

    public function tablePrefix(): string
    {
        return (string) ($this->data['tablePrefix'] ?? PickupModule::PREFIX);
    }

    public function trustedRoot(): string
    {
        $rel = (string) ($this->data['trustedRootRelative'] ?? 'packages/studio-pickup');

        return $this->repoRoot.'/'.ltrim($rel, '/');
    }

    public function migrationsPath(int $version): string
    {
        $rel = $this->releaseSpec($version)['migrationsPathRelative'] ?? null;
        if (! is_string($rel) || $rel === '') {
            throw new SchemaPlanException('studio_schema_map_corrupt', "Missing migrationsPathRelative for v{$version}.");
        }

        return $this->repoRoot.'/'.ltrim($rel, '/');
    }

    /**
     * Merges the pinned studio migration hashes (NEVER read from live filesystem!) with core sets.
     *
     * @param  array<string, mixed>  $coreSchemaMap
     * @return array<string, array<string, mixed>>
     */
    public function buildExpectedSets(array $coreSchemaMap, string $profile, int $version): array
    {
        $release = $this->releaseSpec($version);
        $sets = $coreSchemaMap['profiles'][$profile]['sets'];
        $sets[$this->setId()] = [
            'id' => $this->setId(),
            'package' => $this->package(),
            'name' => 'tenant',
            'version' => $version,
            'scope' => 'tenant',
            'lifecycle' => 'module',
            'connection' => 'app',
            'drivers' => ['pgsql'],
            'requires' => [],
            'prerequisiteSets' => ['axiomasoft/packman-modules:tenant'],
            'migrations' => array_values($release['migrations']),
        ];

        return $sets;
    }

    /**
     * Reconstructs the verified expected PG17 catalog by combining the frozen core baseline from
     * `profiles/schema-map.json` with the pinned studio catalog delta and pinned expectedCatalogDigest.
     * Throws `catalog_baseline_corrupt` if computed digest diverges from the pinned digest.
     *
     * @param  array<string, mixed>  $coreSchemaMap
     */
    public function buildExpectedCatalog(
        array $coreSchemaMap,
        string $profile,
        int $version,
        string $connection,
        string $database,
    ): SchemaCatalogSnapshot {
        $release = $this->releaseSpec($version);
        $coreExpectedDigest = (string) ($coreSchemaMap['profiles'][$profile]['connections']['app']['expectedCatalog'] ?? '');
        $coreBaseline = $coreSchemaMap['catalogBaselines'][$coreExpectedDigest] ?? null;
        if (! is_array($coreBaseline)) {
            throw new SchemaPlanException(
                'catalog_baseline_missing',
                "Core catalog baseline '{$coreExpectedDigest}' missing for profile '{$profile}'.",
            );
        }

        $delta = $release['studioCatalogDelta'] ?? null;
        $pinnedDigest = $release['expectedCatalogDigests'][$profile] ?? null;
        if (! is_array($delta) || ! is_string($pinnedDigest) || $pinnedDigest === '') {
            throw new SchemaPlanException(
                'studio_schema_map_corrupt',
                "Missing pinned studioCatalogDelta or expectedCatalogDigests for profile '{$profile}' v{$version}.",
            );
        }

        $relations = array_merge($coreBaseline['relations'] ?? [], $delta['relations'] ?? []);
        $columns = array_merge($coreBaseline['columns'] ?? [], $delta['columns'] ?? []);
        $constraints = array_merge($coreBaseline['constraints'] ?? [], $delta['constraints'] ?? []);
        $indexes = array_merge($coreBaseline['indexes'] ?? [], $delta['indexes'] ?? []);
        $triggers = array_merge($coreBaseline['triggers'] ?? [], $delta['triggers'] ?? []);
        $functions = array_merge($coreBaseline['functions'] ?? [], $delta['functions'] ?? []);

        ksort($relations, SORT_STRING);
        ksort($columns, SORT_STRING);
        ksort($constraints, SORT_STRING);
        ksort($indexes, SORT_STRING);
        ksort($triggers, SORT_STRING);
        ksort($functions, SORT_STRING);

        $moduleRecords = array_merge($coreBaseline['moduleRecords'] ?? [], $delta['moduleRecords'] ?? []);
        usort($moduleRecords, static function (array $a, array $b): int {
            return strcmp((string) $a['record_type'], (string) $b['record_type'])
                ?: strcmp((string) $a['reference'], (string) $b['reference'])
                ?: strcmp((string) $a['module_name'], (string) $b['module_name']);
        });

        return SchemaCatalogSnapshot::fromNormalizedArray(
            [
                'relations' => $relations,
                'columns' => $columns,
                'constraints' => $constraints,
                'indexes' => $indexes,
                'triggers' => $triggers,
                'functions' => $functions,
                'moduleRecords' => $moduleRecords,
                'catalogDigest' => $pinnedDigest,
            ],
            $connection,
            $database,
            'public',
        );
    }

    /** @return array<string, mixed> */
    private function releaseSpec(int $version): array
    {
        $key = 'v'.$version;
        $spec = $this->data['releases'][$key] ?? null;
        if (! is_array($spec)) {
            throw new SchemaPlanException('studio_schema_map_corrupt', "Studio schema map missing release '{$key}'.");
        }

        return $spec;
    }
}
