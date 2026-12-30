<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Schema;

use Examples\PickupDemo\PickupModule;
use FlexCMS\Schema\Data\SchemaCatalogSnapshot;
use FlexCMS\Schema\Exceptions\SchemaPlanException;

/**
 * Loads the pinned Studio Pickup schema composition manifest (`examples/studio-pickup-demo/schema-map.json`)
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
        $path = $manifestPath ?? rtrim($repoRoot, '/').'/examples/studio-pickup-demo/schema-map.json';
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

        /** @var array<string, mixed> $decoded */
        return new self($decoded, rtrim($repoRoot, '/'));
    }

    /** @return class-string */
    public function providerClass(): string
    {
        $cls = $this->data['provider'] ?? '';
        if (! is_string($cls) || $cls === '') {
            throw new SchemaPlanException('studio_schema_map_corrupt', 'Studio schema map missing provider class.');
        }

        /** @var class-string $cls */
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
        $rel = (string) ($this->data['trustedRootRelative'] ?? 'examples/studio-pickup-demo');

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
     * `config/platform/schema-map.json` with the pinned studio catalog delta and pinned deltaDigest.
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
        return SchemaCatalogSnapshot::core($coreSchemaMap, $profile, $connection, $database)
            ->compose([$this->package() => $this->delta($version)]);
    }

    public function delta(int $version): SchemaCatalogSnapshot
    {
        $release = $this->releaseSpec($version);
        $delta = $release['studioCatalogDelta'] ?? null;
        $pin = $release['deltaDigest'] ?? null;
        if (! is_array($delta) || ! is_string($pin) || $pin === '') {
            throw new SchemaPlanException('studio_schema_map_corrupt', "Missing studio catalog delta or pin for v{$version}.");
        }

        return SchemaCatalogSnapshot::pinned($delta, $pin);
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
