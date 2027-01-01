<?php

declare(strict_types=1);

namespace Flex\Render\Data;

use DomainException;
use Flex\Render\Internal\PathGuard;
use Flex\Render\RenderMode;
use JsonException;

/**
 * Immutable compiled block registry for a single release.
 */
final readonly class BlockRegistry
{
    /**
     * @param  array<string, BlockSpec>  $blocks
     * @param  array<string, array<string, mixed>>  $themes
     * @param  array<string, array<string, mixed>>  $projects
     * @param  array<string, array<string, array{path: string, sha256: string, bytes: int}>>  $compiledViews
     * @param  list<CompatibilityEntry>  $compatibility
     * @param  array<string, string>  $rootMap  Logical root aliases => absolute paths
     */
    public function __construct(
        public string $releaseId,
        public string $baseRelease,
        public string $profile,
        public array $blocks,
        public array $themes,
        public array $projects,
        public ReleaseAssets $assets,
        public array $compiledViews,
        public array $compatibility,
        public array $rootMap,
        public string $bladeCacheDir,
        public string $checksum,
    ) {}

    public function require(string $key): BlockSpec
    {
        if (! isset($this->blocks[$key])) {
            throw new DomainException("unknown_block:{$key}");
        }

        return $this->blocks[$key];
    }

    /**
     * @return array{path: string, sha256: string, bytes: int}
     */
    public function compiledViewMeta(RenderMode $mode, string $logicalKey): array
    {
        $meta = $this->compiledViews[$mode->value][$logicalKey] ?? null;
        if ($meta === null || $meta['path'] === '') {
            throw new DomainException("missing_compiled_view:{$logicalKey}");
        }

        return $meta;
    }

    public function compiledView(RenderMode $mode, string $logicalKey): CompiledViewMeta
    {
        return CompiledViewMeta::fromArray($this->compiledViewMeta($mode, $logicalKey));
    }

    public function compiledViewFile(RenderMode $mode, string $logicalKey): string
    {
        $meta = $this->compiledView($mode, $logicalKey);

        return PathGuard::resolveTrustedRelativeFile($this->bladeCacheDir, $meta->path);
    }

    /**
     * Verifies completeness and cryptographic integrity of sources, manifest, assets, and compiled views.
     */
    public function verifyIntegrity(): void
    {
        $this->verifyTemplateSources();
        $this->verifyManifestAndAssets();
        $this->verifyCompiledViews();
    }

    /**
     * Exports verified editor field and slot descriptors for T09 without server filesystem paths.
     *
     * @return array<string, mixed>
     */
    public function editorSchema(): array
    {
        $blocks = [];
        foreach ($this->blocks as $key => $spec) {
            $blocks[$key] = $spec->toEditorDescriptor();
        }
        ksort($blocks);

        $themes = [];
        foreach ($this->themes as $themeKey => $theme) {
            $themes[$themeKey] = [
                'key' => $theme['key'],
                'parent' => $theme['parent'],
                'defaults' => $theme['defaults'],
                'tokens' => $theme['tokens'],
            ];
        }
        ksort($themes);

        return [
            'releaseId' => $this->releaseId,
            'baseRelease' => $this->baseRelease,
            'profile' => $this->profile,
            'checksum' => $this->checksum,
            'blocks' => $blocks,
            'themes' => $themes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        $blocks = [];
        foreach ($this->blocks as $key => $spec) {
            $blocks[$key] = $spec->toArray();
        }

        $compat = array_map(
            static fn (CompatibilityEntry $entry): array => $entry->toArray(),
            $this->compatibility,
        );

        return [
            'releaseId' => $this->releaseId,
            'baseRelease' => $this->baseRelease,
            'profile' => $this->profile,
            'blocks' => $blocks,
            'themes' => $this->themes,
            'projects' => $this->projects,
            'assets' => $this->assets->toArray(),
            'compiledViews' => $this->compiledViews,
            'compatibility' => $compat,
            'checksum' => $this->checksum,
        ];
    }

    /**
     * Loads a previously cached block registry and verifies its checksum.
     * Full source, manifest, asset, and compiled-view verification runs only when `$verifyArtifacts` is true
     * (activation, compilation, and `flex:doctor`).
     *
     * @param  array<string, string>  $rootMap  Logical root aliases => absolute paths
     */
    public static function fromCacheFile(
        string $cacheFile,
        array $rootMap,
        string $bladeCacheDir,
        string $publicAssetsDir,
        bool $verifyArtifacts = false,
    ): self {
        if (! is_file($cacheFile) || is_link($cacheFile)) {
            throw new DomainException("missing_registry_cache:{$cacheFile}");
        }

        /** @var array<string, mixed> $data */
        $data = require $cacheFile;
        $expectedChecksum = $data['checksum'] ?? '';
        $payload = $data;
        unset($payload['checksum']);
        $actualChecksum = self::computeChecksum($payload);

        if (! is_string($expectedChecksum) || ! hash_equals($actualChecksum, $expectedChecksum)) {
            throw new DomainException('registry_checksum_mismatch');
        }

        /** @var array<string, BlockSpec> $blocks */
        $blocks = [];
        foreach ($data['blocks'] as $key => $blockData) {
            $blocks[(string) $key] = BlockSpec::fromArray($blockData);
        }

        /** @var list<array<string, mixed>> $rawCompat */
        $rawCompat = $data['compatibility'];
        $compat = array_map(
            static fn (array $entry): CompatibilityEntry => CompatibilityEntry::fromArray($entry),
            $rawCompat,
        );

        $rawCompiledViews = $data['compiledViews'] ?? null;
        if (! is_array($rawCompiledViews)) {
            throw new DomainException('compiled_view_mismatch:root');
        }
        $compiledViews = [];
        foreach ($rawCompiledViews as $modeKey => $entries) {
            if (! is_string($modeKey) || ! is_array($entries)) {
                throw new DomainException("compiled_view_mismatch:{$modeKey}");
            }
            $compiledViews[$modeKey] = [];
            foreach ($entries as $logicalKey => $meta) {
                if (
                    ! is_string($logicalKey)
                    || ! is_array($meta)
                    || ! isset($meta['path'], $meta['sha256'], $meta['bytes'])
                    || ! is_string($meta['path'])
                    || ! is_string($meta['sha256'])
                    || ! is_int($meta['bytes'])
                ) {
                    throw new DomainException("compiled_view_mismatch:{$logicalKey}");
                }
                $compiledViews[$modeKey][$logicalKey] = [
                    'path' => $meta['path'],
                    'sha256' => $meta['sha256'],
                    'bytes' => $meta['bytes'],
                ];
            }
        }

        $registry = new self(
            releaseId: $data['releaseId'],
            baseRelease: $data['baseRelease'],
            profile: $data['profile'],
            blocks: $blocks,
            themes: $data['themes'],
            projects: $data['projects'],
            assets: ReleaseAssets::fromArray($data['assets'], $publicAssetsDir),
            compiledViews: $compiledViews,
            compatibility: $compat,
            rootMap: $rootMap,
            bladeCacheDir: $bladeCacheDir,
            checksum: $expectedChecksum,
        );

        if ($verifyArtifacts) {
            $registry->verifyIntegrity();
        }

        return $registry;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function computeChecksum(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function verifyTemplateSources(): void
    {
        $allowedRoots = array_values($this->rootMap);
        $entries = [];

        foreach ($this->blocks as $spec) {
            foreach ($spec->variants as $variantData) {
                $entries[] = $variantData;
            }
        }
        foreach ($this->themes as $theme) {
            foreach ($theme['blocks'] ?? [] as $variants) {
                foreach ($variants as $variantData) {
                    $entries[] = $variantData;
                }
            }
        }
        foreach ($this->projects as $project) {
            foreach ($project['blocks'] ?? [] as $variants) {
                foreach ($variants as $variantData) {
                    $entries[] = $variantData;
                }
            }
        }

        foreach ($entries as $variantData) {
            $rootAlias = $variantData['rootAlias'] ?? '';
            if (! is_string($rootAlias) || ! isset($this->rootMap[$rootAlias])) {
                throw new DomainException("unknown_root_alias:{$rootAlias}");
            }
            $trustedRoot = PathGuard::assertAllowedRoot($this->rootMap[$rootAlias], $allowedRoots);
            $resolved = PathGuard::resolveTrustedRelativeFile($trustedRoot, $variantData['relativePath']);
            if (! hash_equals($variantData['sourceHash'], (string) hash_file('sha256', $resolved))) {
                throw new DomainException("registry_source_drift:{$variantData['relativePath']}");
            }
        }
    }

    private function verifyManifestAndAssets(): void
    {
        $manifestFile = $this->assets->manifestFilePath();
        if (! is_file($manifestFile) || is_link($manifestFile)) {
            throw new DomainException("release_manifest_missing:{$this->releaseId}");
        }

        try {
            $diskManifest = json_decode((string) file_get_contents($manifestFile), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e2) {
            throw new DomainException("release_manifest_invalid:{$this->releaseId}", previous: $e2);
        }

        if ($diskManifest !== $this->assets->manifest) {
            throw new DomainException("release_manifest_mismatch:{$this->releaseId}");
        }

        $expectedPublicPrefix = "/assets/{$this->releaseId}/";
        $manifestDir = dirname($manifestFile);
        $assetGroups = [
            ...($diskManifest['assets'] ?? []),
            ...($diskManifest['javascript'] ?? []),
        ];

        $diskIndex = [];
        foreach ($assetGroups as $asset) {
            $publicPath = (string) ($asset['publicPath'] ?? '');
            if (! str_starts_with($publicPath, $expectedPublicPrefix)) {
                throw new DomainException("release_asset_invalid_path:{$this->releaseId}:{$publicPath}");
            }
            $fileName = basename($publicPath);
            try {
                $resolved = PathGuard::resolveTrustedRelativeFile($manifestDir, $fileName);
            } catch (DomainException $e) {
                throw new DomainException("release_asset_missing:{$this->releaseId}:{$asset['id']}:{$e->getMessage()}", 0, $e);
            }
            $actualBytes = filesize($resolved);
            $actualSha = hash_file('sha256', $resolved);
            if (
                $actualBytes === false
                || $actualBytes !== (int) ($asset['bytes'] ?? -1)
                || $actualSha === false
                || ! hash_equals((string) ($asset['sha256'] ?? ''), $actualSha)
            ) {
                throw new DomainException("release_asset_mismatch:{$this->releaseId}:{$asset['id']}");
            }
            $diskIndex[$asset['id'].'@'.$asset['version']] = $asset;
        }

        foreach ([...array_values($this->assets->themeAssets), ...array_values($this->assets->entries), ...array_values($this->assets->jsEntries)] as $entry) {
            $key = (string) $entry['key'];
            $diskAsset = $diskIndex[$key] ?? null;
            if ($diskAsset === null || ! hash_equals((string) $entry['sha256'], (string) $diskAsset['sha256'])) {
                throw new DomainException("release_asset_missing:{$this->releaseId}:{$key}");
            }
        }
    }

    private function verifyCompiledViews(): void
    {
        foreach ([RenderMode::Public, RenderMode::Preview] as $mode) {
            foreach ($this->compiledViews[$mode->value] ?? [] as $logicalKey => $meta) {
                try {
                    $resolved = PathGuard::resolveTrustedRelativeFile($this->bladeCacheDir, $meta['path']);
                } catch (DomainException $e) {
                    throw new DomainException("compiled_view_mismatch:{$logicalKey}", previous: $e);
                }
                $actualBytes = filesize($resolved);
                $actualSha = hash_file('sha256', $resolved);
                if (
                    $actualBytes === false
                    || $actualBytes !== $meta['bytes']
                    || $actualSha === false
                    || ! hash_equals($meta['sha256'], $actualSha)
                ) {
                    throw new DomainException("compiled_view_mismatch:{$logicalKey}");
                }
            }
        }
    }
}
