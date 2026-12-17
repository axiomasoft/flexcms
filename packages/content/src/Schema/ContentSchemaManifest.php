<?php

declare(strict_types=1);

namespace FlexCMS\Content\Schema;

use FlexCMS\Content\ContentModule;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;

/**
 * Loads the pinned CMS Content schema composition manifest (`packages/content/schema-map.json`)
 * declaring provider registration, trusted root, pinned migration SHA-256 hashes, and pinned PG17
 * catalog baselines without hashing live migration files on the fly.
 */
final readonly class ContentSchemaManifest
{
    /** @param array<string, mixed> $data */
    private function __construct(
        private array $data,
        private string $repoRoot,
    ) {}

    public static function load(string $repoRoot, ?string $manifestPath = null): self
    {
        $path = $manifestPath ?? rtrim($repoRoot, '/').'/packages/content/schema-map.json';
        if (!is_file($path)) {
            throw new SchemaPlanException('content_schema_map_missing', "Content schema map not found at '{$path}'.");
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new SchemaPlanException('content_schema_map_unreadable', "Unable to read content schema map '{$path}'.");
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SchemaPlanException('content_schema_map_corrupt', "Invalid JSON in content schema map '{$path}'.", previous: $e);
        }
        if (!is_array($decoded) || !is_array($decoded['releases'] ?? null)) {
            throw new SchemaPlanException('content_schema_map_corrupt', "Content schema map '{$path}' missing releases block.");
        }

        return new self($decoded, rtrim($repoRoot, '/'));
    }

    /** @return class-string */
    public function providerClass(): string
    {
        /** @var class-string $cls */
        $cls = (string) ($this->data['provider'] ?? '');
        if ($cls === '') {
            throw new SchemaPlanException('content_schema_map_corrupt', 'Content schema map missing provider class.');
        }

        return $cls;
    }

    public function setId(): string
    {
        return (string) ($this->data['setId'] ?? ContentModule::SET_ID);
    }

    public function package(): string
    {
        return (string) ($this->data['package'] ?? ContentModule::PACKAGE);
    }

    public function tablePrefix(): string
    {
        return (string) ($this->data['tablePrefix'] ?? ContentModule::PREFIX);
    }

    public function trustedRoot(): string
    {
        $rel = (string) ($this->data['trustedRootRelative'] ?? 'packages/content');

        return $this->repoRoot.'/'.ltrim($rel, '/');
    }

    /**
     * @param array<string, mixed> $coreSchemaMap
     * @return array<string, array<string, mixed>>
     */
    public function buildExpectedSets(array $coreSchemaMap, string $profile, int $version = 1): array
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
            'prerequisiteSets' => ['axiomasoft/packman-modules:tenant', 'flexcms/sites:tenant'],
            'migrations' => array_values($release['migrations']),
        ];

        return $sets;
    }

    /**
     * @param array<string, mixed> $coreSchemaMap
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
        if (!is_array($coreBaseline)) {
            throw new SchemaPlanException(
                'catalog_baseline_missing',
                "Core catalog baseline '{$coreExpectedDigest}' missing for profile '{$profile}'.",
            );
        }

        // Verify core baseline integrity against its own pinned digest before composing.
        SchemaCatalogSnapshot::fromNormalizedArray(
            [
                ...$coreBaseline,
                'catalogDigest' => $coreExpectedDigest,
            ],
            $connection,
            $database,
            'public',
        );

        $delta = $release['contentCatalogDelta'] ?? null;
        $pinnedDeltaDigest = $release['deltaDigest'] ?? null;
        if (!is_array($delta) || !is_string($pinnedDeltaDigest) || $pinnedDeltaDigest === '') {
            throw new SchemaPlanException(
                'content_schema_map_corrupt',
                "Missing pinned contentCatalogDelta or deltaDigest for v{$version}.",
            );
        }

        // Verify package-owned delta integrity independently of other profile packages.
        $normalizedDelta = [
            'relations' => is_array($delta['relations'] ?? null) ? $delta['relations'] : [],
            'columns' => is_array($delta['columns'] ?? null) ? $delta['columns'] : [],
            'constraints' => is_array($delta['constraints'] ?? null) ? $delta['constraints'] : [],
            'indexes' => is_array($delta['indexes'] ?? null) ? $delta['indexes'] : [],
            'triggers' => is_array($delta['triggers'] ?? null) ? $delta['triggers'] : [],
            'functions' => is_array($delta['functions'] ?? null) ? $delta['functions'] : [],
            'moduleRecords' => is_array($delta['moduleRecords'] ?? null) ? $delta['moduleRecords'] : [],
        ];
        foreach (['relations', 'columns', 'constraints', 'indexes', 'triggers', 'functions'] as $section) {
            ksort($normalizedDelta[$section], SORT_STRING);
        }
        usort($normalizedDelta['moduleRecords'], static function (array $a, array $b): int {
            return strcmp((string) $a['record_type'], (string) $b['record_type'])
                ?: strcmp((string) $a['reference'], (string) $b['reference'])
                ?: strcmp((string) $a['module_name'], (string) $b['module_name']);
        });
        $computedDeltaDigest = SchemaCatalogSnapshot::computeDigest($normalizedDelta);
        if (!hash_equals($pinnedDeltaDigest, $computedDeltaDigest)) {
            throw new SchemaPlanException(
                'catalog_baseline_corrupt',
                "Content catalog delta digest mismatch: declared '{$pinnedDeltaDigest}', computed '{$computedDeltaDigest}'.",
                ['declared' => $pinnedDeltaDigest, 'computed' => $computedDeltaDigest],
            );
        }

        $relations = array_merge($coreBaseline['relations'] ?? [], $normalizedDelta['relations']);
        $columns = array_merge($coreBaseline['columns'] ?? [], $normalizedDelta['columns']);
        $constraints = array_merge($coreBaseline['constraints'] ?? [], $normalizedDelta['constraints']);
        $indexes = array_merge($coreBaseline['indexes'] ?? [], $normalizedDelta['indexes']);
        $triggers = array_merge($coreBaseline['triggers'] ?? [], $normalizedDelta['triggers']);
        $functions = array_merge($coreBaseline['functions'] ?? [], $normalizedDelta['functions']);

        ksort($relations, SORT_STRING);
        ksort($columns, SORT_STRING);
        ksort($constraints, SORT_STRING);
        ksort($indexes, SORT_STRING);
        ksort($triggers, SORT_STRING);
        ksort($functions, SORT_STRING);

        $moduleRecords = array_merge($coreBaseline['moduleRecords'] ?? [], $normalizedDelta['moduleRecords']);
        usort($moduleRecords, static function (array $a, array $b): int {
            return strcmp((string) $a['record_type'], (string) $b['record_type'])
                ?: strcmp((string) $a['reference'], (string) $b['reference'])
                ?: strcmp((string) $a['module_name'], (string) $b['module_name']);
        });

        $merged = [
            'relations' => $relations,
            'columns' => $columns,
            'constraints' => $constraints,
            'indexes' => $indexes,
            'triggers' => $triggers,
            'functions' => $functions,
            'moduleRecords' => $moduleRecords,
        ];

        return SchemaCatalogSnapshot::fromNormalizedArray(
            [
                ...$merged,
                'catalogDigest' => SchemaCatalogSnapshot::computeDigest($merged),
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
        if (!is_array($spec)) {
            throw new SchemaPlanException('content_schema_map_corrupt', "Content schema map missing release '{$key}'.");
        }

        return $spec;
    }
}
