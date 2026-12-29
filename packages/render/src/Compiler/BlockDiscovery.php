<?php

declare(strict_types=1);

namespace FlexCMS\Render\Compiler;

use DomainException;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockSpec;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Internal\PathGuard;
use JsonException;

/**
 * Discovers and validates package, theme, and project block directories while
 * enforcing allowed roots, symlink rejection, duplicate checks, and manifest loading.
 */
final class BlockDiscovery
{
    /** @var list<string> */
    public const array ALLOWED_THEME_KEYS = ['key', 'parent', 'defaults', 'tokens'];

    /** @var array<string, string> */
    private array $rootMap = [];

    /**
     * @param  list<string>  $allowedRoots
     */
    public function __construct(
        private readonly array $allowedRoots,
    ) {}

    /**
     * Returns validated package sources in deterministic composer-name order,
     * rejecting duplicate module names and duplicate component classes.
     *
     * @return list<array{source: BlockPackageSource, realRoot: string, rootAlias: string}>
     */
    public function discoverSources(ReleaseInputs $inputs): array
    {
        $sortedSources = $inputs->sources;
        usort(
            $sortedSources,
            static fn (BlockPackageSource $a, BlockPackageSource $b): int => strcmp(
                $a->manifest->composerName,
                $b->manifest->composerName,
            ),
        );

        $seenModules = [];
        $seenComponents = [];
        $discovered = [];

        foreach ($sortedSources as $source) {
            $moduleName = $source->manifest->composerName;
            if (isset($seenModules[$moduleName])) {
                throw new DomainException("duplicate_module:{$moduleName}");
            }
            $seenModules[$moduleName] = true;

            $realRoot = PathGuard::assertAllowedRoot($source->root, $this->allowedRoots);
            $rootAlias = 'pkg:'.$moduleName;
            $this->rootMap[$rootAlias] = $realRoot;

            foreach ($source->manifest->components as $componentClass) {
                if (isset($seenComponents[$componentClass])) {
                    throw new DomainException("duplicate_component:{$componentClass}");
                }
                $seenComponents[$componentClass] = true;
            }

            $discovered[] = [
                'source' => $source,
                'realRoot' => $realRoot,
                'rootAlias' => $rootAlias,
            ];
        }

        return $discovered;
    }

    /**
     * Resolves the block folder relative to the package root without leaking absolute paths into cache.
     */
    public function resolveBlockDirectory(
        string $componentClass,
        string $namespacePrefix,
        string $realRoot,
    ): string {
        $relativeNs = substr($componentClass, strlen($namespacePrefix));
        $classRel = str_replace('\\', '/', $relativeNs).'.php';
        $defPath = PathGuard::resolveWithinRoot($realRoot, 'blocks/'.$classRel, $this->allowedRoots);

        return dirname($defPath);
    }

    /**
     * @param  list<string>  $declaredViews
     * @param  list<string>  $declaredAssets
     */
    public function assertNoUnexpectedBlockFiles(
        string $blockDir,
        string $realRoot,
        array $declaredViews,
        array $declaredAssets,
    ): void {
        foreach (['views' => $declaredViews, 'assets' => $declaredAssets] as $subDir => $declared) {
            $targetDir = $blockDir.DIRECTORY_SEPARATOR.$subDir;
            $files = PathGuard::scanFiles($targetDir, $realRoot, $this->allowedRoots);
            foreach ($files as $rel) {
                $fullRel = $subDir.'/'.$rel;
                if (! in_array($fullRel, $declared, true)) {
                    throw new DomainException("unexpected_package_file:{$fullRel}");
                }
            }
        }
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function loadLangFiles(string $blockDir, string $blockSubPath, string $realRoot): array
    {
        $langDir = $blockDir.DIRECTORY_SEPARATOR.'lang';
        $files = PathGuard::scanFiles($langDir, $realRoot, $this->allowedRoots);
        $lang = [];
        foreach ($files as $file) {
            if (! str_ends_with($file, '.php')) {
                throw new DomainException("unexpected_lang_file:{$file}");
            }
            $locale = pathinfo($file, PATHINFO_FILENAME);
            $resolved = PathGuard::resolveWithinRoot($realRoot, $blockSubPath.'/lang/'.$file, $this->allowedRoots);
            $loaded = require $resolved;
            if (! is_array($loaded)) {
                throw new DomainException("invalid_lang_file:{$file}");
            }
            $normalized = [];
            foreach ($loaded as $langKey => $langValue) {
                $normalized[(string) $langKey] = (string) $langValue;
            }
            $lang[$locale] = $normalized;
        }

        return $lang;
    }

    /**
     * Loads and validates a theme directory manifest and registers its root alias.
     *
     * @param  array<string, true>  $seenKeys
     * @return array{realTheme: string, rootAlias: string, manifest: array<string, mixed>, key: string, parent: ?string}
     */
    public function discoverTheme(string $themeDir, array &$seenKeys): array
    {
        $realTheme = PathGuard::assertAllowedRoot($themeDir, $this->allowedRoots);
        $manifestPath = PathGuard::resolveWithinRoot($realTheme, 'theme.json', $this->allowedRoots);
        $manifest = $this->decodeJsonFile($manifestPath, 'invalid_theme_manifest');

        if (array_diff(array_keys($manifest), self::ALLOWED_THEME_KEYS) !== []) {
            throw new DomainException('invalid_theme_manifest:extra_keys');
        }

        $themeKey = $manifest['key'] ?? '';
        if (! is_string($themeKey) || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $themeKey) !== 1) {
            throw new DomainException("invalid_theme_key:{$themeKey}");
        }
        if (isset($seenKeys[$themeKey])) {
            throw new DomainException("duplicate_theme:{$themeKey}");
        }
        $seenKeys[$themeKey] = true;

        $parent = $manifest['parent'] ?? null;
        if ($parent !== null && ! is_string($parent)) {
            throw new DomainException("invalid_theme_parent:{$themeKey}");
        }

        $rootAlias = 'theme:'.$themeKey;
        $this->rootMap[$rootAlias] = $realTheme;

        return [
            'realTheme' => $realTheme,
            'rootAlias' => $rootAlias,
            'manifest' => $manifest,
            'key' => $themeKey,
            'parent' => $parent,
        ];
    }

    /**
     * Returns validated studio/{site} roots in deterministic siteId order and registers their root aliases.
     *
     * @param  array<string, string>  $studio
     * @return list<array{siteId: string, realRoot: string, rootAlias: string}>
     */
    public function discoverStudio(array $studio): array
    {
        $siteIds = array_keys($studio);
        sort($siteIds, SORT_STRING);

        $discovered = [];
        foreach ($siteIds as $siteId) {
            $studioRoot = PathGuard::assertAllowedRoot($studio[$siteId], $this->allowedRoots);
            $rootAlias = 'studio:'.$siteId;
            $this->rootMap[$rootAlias] = $studioRoot;

            $discovered[] = [
                'siteId' => $siteId,
                'realRoot' => $studioRoot,
                'rootAlias' => $rootAlias,
            ];
        }

        return $discovered;
    }

    /**
     * Returns validated project roots in deterministic siteId order and registers their root aliases.
     *
     * @param  array<string, string>  $projects
     * @return list<array{siteId: string, realRoot: string, rootAlias: string}>
     */
    public function discoverProjects(array $projects): array
    {
        return $this->discoverStudio($projects);
    }

    /**
     * Scans a theme or project `blocks/` directory and groups files by known block key.
     *
     * @param  array<string, BlockSpec>  $blocks
     * @return array<string, list<string>>
     */
    public function scanOverrideBlocks(string $realRoot, array $blocks): array
    {
        $blocksRoot = $realRoot.DIRECTORY_SEPARATOR.'blocks';
        $allFiles = PathGuard::scanFiles($blocksRoot, $realRoot, $this->allowedRoots);
        if ($allFiles === []) {
            return [];
        }

        $byBlock = [];
        foreach ($allFiles as $rel) {
            $parts = explode('/', $rel);
            if (count($parts) !== 2) {
                throw new DomainException("unexpected_override_file:blocks/{$rel}");
            }
            [$blockKey, $fileName] = $parts;
            if (! isset($blocks[$blockKey])) {
                throw new DomainException("unknown_block_override:{$blockKey}");
            }
            $byBlock[$blockKey][] = $fileName;
        }

        foreach ($byBlock as $blockKey => $files) {
            if (! in_array('override.json', $files, true)) {
                throw new DomainException("missing_override_manifest:{$blockKey}");
            }
        }

        return $byBlock;
    }

    public function rootForPackage(ReleaseInputs $inputs, string $composerName): string
    {
        foreach ($inputs->sources as $source) {
            if ($source->manifest->composerName === $composerName) {
                return PathGuard::assertAllowedRoot($source->root, $this->allowedRoots);
            }
        }

        throw new DomainException("unknown_package_root:{$composerName}");
    }

    /**
     * @return array<string, string>
     */
    public function rootMap(): array
    {
        return $this->rootMap;
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeJsonFile(string $path, string $errorCode): array
    {
        try {
            $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainException("{$errorCode}:{$path}", previous: $e);
        }

        if (! is_array($decoded)) {
            throw new DomainException("{$errorCode}:{$path}");
        }

        return $decoded;
    }
}
