<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

use DomainException;
use FlexCMS\Render\Internal\PathGuard;
use FlexCMS\Render\RenderMode;

/**
 * Immutable compiled block registry for a single release.
 */
final readonly class BlockRegistry
{
    /**
     * @param array<string, BlockSpec> $blocks
     * @param array<string, array<string, mixed>> $themes
     * @param array<string, array<string, mixed>> $projects
     * @param array<string, array<string, string>> $compiledViews Mode => logicalKey => relative compiled file path
     * @param list<CompatibilityEntry> $compatibility
     * @param array<string, string> $rootMap Logical root aliases => absolute paths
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
        if (!isset($this->blocks[$key])) {
            throw new DomainException("unknown_block:{$key}");
        }

        return $this->blocks[$key];
    }

    public function compiledViewFile(RenderMode $mode, string $logicalKey): string
    {
        $relative = $this->compiledViews[$mode->value][$logicalKey] ?? null;
        if (!is_string($relative) || $relative === '') {
            throw new DomainException("missing_compiled_view:{$logicalKey}");
        }

        return PathGuard::resolveWithinRoot($this->bladeCacheDir, $relative, [$this->bladeCacheDir]);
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
     * Loads a previously cached bootstrap/cache/flex-blocks.php registry and verifies its integrity.
     *
     * @param array<string, string> $rootMap Logical root aliases => absolute paths
     */
    public static function fromCacheFile(
        string $cacheFile,
        array $rootMap,
        string $bladeCacheDir,
        string $publicAssetsDir,
    ): self {
        if (!is_file($cacheFile) || is_link($cacheFile)) {
            throw new DomainException("missing_registry_cache:{$cacheFile}");
        }

        /** @var array<string, mixed> $data */
        $data = require $cacheFile;
        $expectedChecksum = $data['checksum'] ?? '';
        $payload = $data;
        unset($payload['checksum']);
        $actualChecksum = self::computeChecksum($payload);

        if (!is_string($expectedChecksum) || !hash_equals($actualChecksum, $expectedChecksum)) {
            throw new DomainException('registry_checksum_mismatch');
        }

        $allowedRoots = array_values($rootMap);
        foreach ($data['blocks'] as $blockData) {
            foreach ($blockData['variants'] as $variantData) {
                $rootAlias = $variantData['rootAlias'];
                if (!isset($rootMap[$rootAlias])) {
                    throw new DomainException("unknown_root_alias:{$rootAlias}");
                }
                $resolved = PathGuard::resolveWithinRoot($rootMap[$rootAlias], $variantData['relativePath'], $allowedRoots);
                if (!hash_equals($variantData['sourceHash'], hash_file('sha256', $resolved))) {
                    throw new DomainException("registry_source_drift:{$variantData['relativePath']}");
                }
            }
        }

        $blocks = [];
        foreach ($data['blocks'] as $key => $blockData) {
            $blocks[$key] = BlockSpec::fromArray($blockData);
        }

        $compat = array_map(
            static fn (array $entry): CompatibilityEntry => CompatibilityEntry::fromArray($entry),
            $data['compatibility'],
        );

        return new self(
            releaseId: $data['releaseId'],
            baseRelease: $data['baseRelease'],
            profile: $data['profile'],
            blocks: $blocks,
            themes: $data['themes'],
            projects: $data['projects'],
            assets: ReleaseAssets::fromArray($data['assets'], $publicAssetsDir),
            compiledViews: $data['compiledViews'],
            compatibility: $compat,
            rootMap: $rootMap,
            bladeCacheDir: $bladeCacheDir,
            checksum: $expectedChecksum,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function computeChecksum(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
