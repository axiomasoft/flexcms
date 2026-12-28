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
        if (! is_file($path)) {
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
        if (! is_array($decoded) || ! is_array($decoded['releases'] ?? null)) {
            throw new SchemaPlanException('content_schema_map_corrupt', "Content schema map '{$path}' missing releases block.");
        }

        /** @var array<string, mixed> $decoded */
        return new self($decoded, rtrim($repoRoot, '/'));
    }

    /** @return class-string */
    public function providerClass(): string
    {
        $raw = $this->data['provider'] ?? '';
        if (! is_string($raw) || $raw === '') {
            throw new SchemaPlanException('content_schema_map_corrupt', 'Content schema map missing provider class.');
        }

        /** @var class-string $cls */
        $cls = $raw;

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
     * @param  array<string, mixed>  $coreSchemaMap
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
     * @param  array<string, mixed>  $coreSchemaMap
     */
    public function buildExpectedCatalog(
        array $coreSchemaMap,
        string $profile,
        int $version,
        string $connection,
        string $database,
    ): SchemaCatalogSnapshot {
        return SchemaCatalogSnapshot::core($coreSchemaMap, $profile, $connection, $database)
            ->compose([$this->package() => $this->delta($version)]);
    }

    public function delta(int $version): SchemaCatalogSnapshot
    {
        $release = $this->releaseSpec($version);
        $delta = $release['contentCatalogDelta'] ?? null;
        $pin = $release['deltaDigest'] ?? null;
        if (! is_array($delta) || ! is_string($pin) || $pin === '') {
            throw new SchemaPlanException('content_schema_map_corrupt', "Missing content catalog delta or pin for v{$version}.");
        }

        return SchemaCatalogSnapshot::pinned($delta, $pin);
    }

    /** @return array<string, mixed> */
    private function releaseSpec(int $version): array
    {
        $key = 'v'.$version;
        $spec = $this->data['releases'][$key] ?? null;
        if (! is_array($spec)) {
            throw new SchemaPlanException('content_schema_map_corrupt', "Content schema map missing release '{$key}'.");
        }

        return $spec;
    }
}
