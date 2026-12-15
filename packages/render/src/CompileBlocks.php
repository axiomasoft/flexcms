<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use DomainException;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\BlockSpec;
use FlexCMS\Render\Data\CompatibilityEntry;
use FlexCMS\Render\Data\OverrideDescriptor;
use FlexCMS\Render\Data\ReleaseAssets;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Data\ViewContract;
use FlexCMS\Render\Internal\PathGuard;
use FlexCMS\Render\Internal\TemplateGuard;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Render\Themes\CheckOverride;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use JsonException;
use PhpToken;

/**
 * Compiles trusted block definitions, themes, project overrides, CSS manifests,
 * and precompiled Blade templates into an immutable release BlockRegistry.
 */
final class CompileBlocks
{
    /** @var list<string> */
    private const array ALLOWED_OVERRIDE_KEYS = [
        'block',
        'variant',
        'owner',
        'baseRelease',
        'basePath',
        'baseHash',
        'viewContract',
        'assets',
        'assetVersion',
        'requiredSlots',
    ];

    /** @var list<string> */
    private const array ALLOWED_THEME_KEYS = ['key', 'parent', 'defaults', 'tokens'];

    public function __construct(
        private readonly CheckOverride $checkOverride = new CheckOverride(),
    ) {}

    public function handle(ReleaseInputs $inputs): BlockRegistry
    {
        $this->validateInputs($inputs);
        $themeply = $this->validateThemeply($inputs);

        $assetEntries = [];
        $rootMap = [];
        $compatibility = [];

        $blocks = $this->compileSources($inputs, $assetEntries, $rootMap);
        $themes = $this->compileThemes($inputs, $blocks, $themeply, $assetEntries, $compatibility, $rootMap, $themeAssets);
        $projects = $this->compileProjects($inputs, $blocks, $assetEntries, $compatibility, $rootMap);

        $compiledViews = $this->warmBladeTemplates($inputs, $blocks, $themes, $projects);
        $releaseAssets = $this->writeReleaseManifest($inputs, $themeply, $themeAssets, $assetEntries);

        $payload = [
            'releaseId' => $inputs->releaseId,
            'baseRelease' => $inputs->baseRelease,
            'profile' => $inputs->profile,
            'blocks' => array_map(static fn (BlockSpec $s): array => $s->toArray(), $blocks),
            'themes' => $themes,
            'projects' => $projects,
            'assets' => $releaseAssets->toArray(),
            'compiledViews' => $compiledViews,
            'compatibility' => array_map(static fn (CompatibilityEntry $e): array => $e->toArray(), $compatibility),
        ];

        $checksum = BlockRegistry::computeChecksum($payload);
        $payload['checksum'] = $checksum;
        $this->writeRegistryCache($inputs->cacheFile, $payload);

        return new BlockRegistry(
            releaseId: $inputs->releaseId,
            baseRelease: $inputs->baseRelease,
            profile: $inputs->profile,
            blocks: $blocks,
            themes: $themes,
            projects: $projects,
            assets: $releaseAssets,
            compiledViews: $compiledViews,
            compatibility: $compatibility,
            rootMap: $rootMap,
            bladeCacheDir: $inputs->bladeCacheDir,
            checksum: $checksum,
        );
    }

    private function validateInputs(ReleaseInputs $inputs): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*$/i', $inputs->releaseId)) {
            throw new DomainException("invalid_release_id:{$inputs->releaseId}");
        }
        if (!in_array($inputs->profile, ['cms', 'store', 'studio'], true)) {
            throw new DomainException("unsupported_profile:{$inputs->profile}");
        }
        if ($inputs->allowedRoots === []) {
            throw new DomainException('missing_allowed_roots');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateThemeply(ReleaseInputs $inputs): array
    {
        $cfg = $inputs->themeply;
        $packageJsonPath = $cfg['packageJsonPath'] ?? null;
        $distDir = $cfg['distDir'] ?? null;
        $exportKey = $cfg['export'] ?? './reset.css';

        if (!is_string($packageJsonPath) || !is_file($packageJsonPath) || is_link($packageJsonPath)) {
            throw new DomainException('themeply_package_missing');
        }
        if (!is_string($distDir) || !is_dir($distDir) || is_link($distDir)) {
            throw new DomainException('themeply_dist_missing');
        }

        $pkg = $this->decodeJsonFile($packageJsonPath, 'themeply_package_invalid');
        $exportTarget = $pkg['exports'][$exportKey] ?? null;
        if (!is_string($exportTarget)) {
            throw new DomainException("themeply_export_missing:{$exportKey}");
        }

        $relativeDist = ltrim(str_replace('./dist/', '', $exportTarget), './');
        $entryFile = PathGuard::resolveWithinRoot($distDir, $relativeDist, [$distDir]);
        $actualSha = hash_file('sha256', $entryFile);
        $expectedSha = $cfg['sourceSha256'] ?? null;

        if (!is_string($expectedSha) || !hash_equals($expectedSha, $actualSha)) {
            throw new DomainException('themeply_source_mismatch');
        }

        $accent = $cfg['variants'][$inputs->profile] ?? null;
        if (!is_string($accent) || !preg_match('/^#[0-9a-f]{3,8}$/i', $accent)) {
            throw new DomainException("themeply_profile_missing:{$inputs->profile}");
        }

        return [
            'package' => $pkg['name'] ?? '@themeply/css',
            'commit' => $cfg['commit'] ?? '',
            'lock' => $cfg['lock'] ?? '',
            'export' => $exportKey,
            'sourceSha256' => $actualSha,
            'entryFile' => $entryFile,
            'accent' => $accent,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $assetEntries
     * @param array<string, string> $rootMap
     * @return array<string, BlockSpec>
     */
    private function compileSources(ReleaseInputs $inputs, array &$assetEntries, array &$rootMap): array
    {
        $seenModules = [];
        $sortedSources = $inputs->sources;
        usort(
            $sortedSources,
            static fn (BlockPackageSource $a, BlockPackageSource $b): int => strcmp(
                $a->manifest->composerName,
                $b->manifest->composerName,
            ),
        );

        $blocks = [];
        $seenComponents = [];

        foreach ($sortedSources as $source) {
            $moduleName = $source->manifest->composerName;
            if (isset($seenModules[$moduleName])) {
                throw new DomainException("duplicate_module:{$moduleName}");
            }
            $seenModules[$moduleName] = true;

            $realRoot = PathGuard::assertAllowedRoot($source->root, $inputs->allowedRoots);
            $rootAlias = 'pkg:' . $moduleName;
            $rootMap[$rootAlias] = $realRoot;

            foreach ($source->manifest->components as $componentClass) {
                if (isset($seenComponents[$componentClass])) {
                    throw new DomainException("duplicate_component:{$componentClass}");
                }
                $seenComponents[$componentClass] = true;

                $spec = $this->compileBlockDefinition(
                    $inputs,
                    $source,
                    $realRoot,
                    $rootAlias,
                    $componentClass,
                    $assetEntries,
                );

                if (isset($blocks[$spec->key])) {
                    throw new DomainException("duplicate_block_key:{$spec->key}");
                }
                $blocks[$spec->key] = $spec;
            }
        }

        ksort($blocks, SORT_STRING);

        return $blocks;
    }

    /**
     * @param array<string, array<string, mixed>> $assetEntries
     */
    private function compileBlockDefinition(
        ReleaseInputs $inputs,
        BlockPackageSource $source,
        string $realRoot,
        string $rootAlias,
        string $componentClass,
        array &$assetEntries,
    ): BlockSpec {
        if (!str_starts_with($componentClass, $source->namespacePrefix)) {
            throw new DomainException("foreign_component_namespace:{$componentClass}");
        }
        if (!class_exists($componentClass) || !method_exists($componentClass, 'describe')) {
            throw new DomainException("missing_definition:{$componentClass}");
        }

        /** @var array<string, mixed> $raw */
        $raw = $componentClass::describe();
        $key = $raw['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-z0-9-]+\.[a-z0-9-]+$/', $key)) {
            throw new DomainException("invalid_block_key:{$key}");
        }

        $schemaVersion = (int) ($raw['schemaVersion'] ?? 0);
        $viewContract = (int) ($raw['viewContract'] ?? 0);
        if ($schemaVersion < 1 || $viewContract < 1) {
            throw new DomainException("invalid_block_version:{$key}");
        }

        $allowedSlots = $this->normalizeSlots($raw, $key);
        $publicData = $raw['publicData'] ?? [];
        if (!is_array($publicData) || empty($publicData['required'])) {
            throw new DomainException("invalid_public_data:{$key}");
        }
        $reader = $publicData['reader'] ?? null;
        if (is_string($reader) && $inputs->profile !== 'store') {
            if (preg_match('/^(?:Commerz|FlexStore\\\\Storefront)\\\\/', $reader) === 1) {
                throw new DomainException("forbidden_store_dependency:{$reader}");
            }
        }

        $blockDir = $this->resolveBlockDirectory($componentClass, $source->namespacePrefix, $realRoot, $inputs->allowedRoots);
        $blockSubPath = ltrim(str_replace(DIRECTORY_SEPARATOR, '/', substr($blockDir, strlen($realRoot))), '/');

        $variants = [];
        $allowFallback = [];
        $declaredViewRelatives = [];
        $declaredAssetRelatives = [];

        $baseCssEntries = $this->registerPackageCssList(
            $raw['baseCss'] ?? [],
            $key,
            'base',
            (int) ($raw['assetVersion'] ?? 1),
            $realRoot,
            $blockSubPath,
            $inputs->allowedRoots,
            $assetEntries,
            $declaredAssetRelatives,
        );

        $rawVariants = $raw['variants'] ?? [];
        if (!is_array($rawVariants) || !isset($rawVariants['default'])) {
            throw new DomainException("missing_default_variant:{$key}");
        }

        foreach ($rawVariants as $variantName => $variantCfg) {
            $viewRel = PathGuard::assertSafeRelativePath((string) ($variantCfg['view'] ?? ''));
            $pkgRelView = $blockSubPath . '/' . $viewRel;
            $resolvedView = PathGuard::resolveWithinRoot($realRoot, $pkgRelView, $inputs->allowedRoots);
            $sourceCode = (string) file_get_contents($resolvedView);
            TemplateGuard::assertSafeTemplate($sourceCode, $pkgRelView);
            $declaredViewRelatives[] = $viewRel;

            $variantCssEntries = $this->registerPackageCssList(
                $variantCfg['css'] ?? [],
                $key,
                (string) $variantName,
                (int) ($raw['assetVersion'] ?? 1),
                $realRoot,
                $blockSubPath,
                $inputs->allowedRoots,
                $assetEntries,
                $declaredAssetRelatives,
            );

            $assetKeys = array_merge(
                array_column($baseCssEntries, 'key'),
                array_column($variantCssEntries, 'key'),
            );

            $variants[(string) $variantName] = [
                'layer' => 'package',
                'owner' => $source->manifest->composerName,
                'rootAlias' => $rootAlias,
                'relativePath' => $pkgRelView,
                'path' => 'packages/' . basename($realRoot) . '/' . $pkgRelView,
                'sourceHash' => hash('sha256', $sourceCode),
                'viewContract' => $viewContract,
                'assetsReady' => true,
                'assetPolicy' => 'inherit',
                'assetKeys' => $assetKeys,
            ];
            $allowFallback[(string) $variantName] = (bool) ($variantCfg['allowFallback'] ?? false);
        }

        $this->assertNoUnexpectedBlockFiles(
            $blockDir,
            $realRoot,
            $inputs->allowedRoots,
            $declaredViewRelatives,
            $declaredAssetRelatives,
        );

        $lang = $this->loadLangFiles($blockDir, $blockSubPath, $realRoot, $inputs->allowedRoots);

        return new BlockSpec(
            key: $key,
            owner: $source->manifest->composerName,
            schemaVersion: $schemaVersion,
            viewContract: $viewContract,
            allowedSlots: $allowedSlots,
            fields: $raw['fields'] ?? [],
            variants: $variants,
            allowFallback: $allowFallback,
            baseCss: $baseCssEntries,
            publicData: $publicData,
            lang: $lang,
            schemaRef: isset($raw['schemaRef']) ? (string) $raw['schemaRef'] : null,
            assetVersion: (int) ($raw['assetVersion'] ?? 1),
        );
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<string>
     */
    private function normalizeSlots(array $raw, string $key): array
    {
        if (isset($raw['slots']) && is_array($raw['slots']) && $raw['slots'] !== []) {
            return array_values(array_map('strval', $raw['slots']));
        }
        if (isset($raw['slot']) && is_string($raw['slot']) && $raw['slot'] !== '') {
            return [$raw['slot']];
        }

        throw new DomainException("missing_slots:{$key}");
    }

    /**
     * Resolves the block folder relative to the package root without leaking absolute paths into cache.
     *
     * @param list<string> $allowedRoots
     */
    private function resolveBlockDirectory(
        string $componentClass,
        string $namespacePrefix,
        string $realRoot,
        array $allowedRoots,
    ): string {
        $relativeNs = substr($componentClass, strlen($namespacePrefix));
        $classRel = str_replace('\\', '/', $relativeNs) . '.php';
        $defPath = PathGuard::resolveWithinRoot($realRoot, 'blocks/' . $classRel, $allowedRoots);

        return dirname($defPath);
    }

    /**
     * @param list<string> $cssList
     * @param list<string> $allowedRoots
     * @param array<string, array<string, mixed>> $assetEntries
     * @param list<string> $declaredAssetRelatives
     * @return list<array<string, mixed>>
     */
    private function registerPackageCssList(
        array $cssList,
        string $blockKey,
        string $scopeName,
        int $assetVersion,
        string $realRoot,
        string $blockSubPath,
        array $allowedRoots,
        array &$assetEntries,
        array &$declaredAssetRelatives,
    ): array {
        $result = [];
        foreach ($cssList as $cssRel) {
            $cleanRel = PathGuard::assertSafeRelativePath((string) $cssRel);
            $pkgRel = $blockSubPath . '/' . $cleanRel;
            $resolved = PathGuard::resolveWithinRoot($realRoot, $pkgRel, $allowedRoots);
            $sha = hash_file('sha256', $resolved);
            $logicalId = $blockKey . ':' . pathinfo($cleanRel, PATHINFO_FILENAME);
            $key = $logicalId . '@' . $assetVersion;

            if (isset($assetEntries[$key]) && !hash_equals($assetEntries[$key]['sha256'], $sha)) {
                throw new DomainException("asset_version_conflict:{$key}");
            }

            $entry = [
                'key' => $key,
                'id' => $logicalId,
                'version' => $assetVersion,
                'type' => 'text/css',
                'sha256' => $sha,
                'bytes' => filesize($resolved),
                'sourceFile' => $resolved,
                'fileName' => str_replace('.', '-', $blockKey) . '-' . pathinfo($cleanRel, PATHINFO_FILENAME) . '-' . substr($sha, 0, 12) . '.css',
                'scope' => $scopeName,
            ];
            $assetEntries[$key] = $entry;
            $declaredAssetRelatives[] = $cleanRel;
            $result[] = $entry;
        }

        return $result;
    }

    /**
     * @param list<string> $allowedRoots
     * @param list<string> $declaredViews
     * @param list<string> $declaredAssets
     */
    private function assertNoUnexpectedBlockFiles(
        string $blockDir,
        string $realRoot,
        array $allowedRoots,
        array $declaredViews,
        array $declaredAssets,
    ): void {
        foreach (['views' => $declaredViews, 'assets' => $declaredAssets] as $subDir => $declared) {
            $targetDir = $blockDir . DIRECTORY_SEPARATOR . $subDir;
            $files = PathGuard::scanFiles($targetDir, $realRoot, $allowedRoots);
            foreach ($files as $rel) {
                $fullRel = $subDir . '/' . $rel;
                if (!in_array($fullRel, $declared, true)) {
                    throw new DomainException("unexpected_package_file:{$fullRel}");
                }
            }
        }
    }

    /**
     * @param list<string> $allowedRoots
     * @return array<string, array<string, string>>
     */
    private function loadLangFiles(string $blockDir, string $blockSubPath, string $realRoot, array $allowedRoots): array
    {
        $langDir = $blockDir . DIRECTORY_SEPARATOR . 'lang';
        $files = PathGuard::scanFiles($langDir, $realRoot, $allowedRoots);
        $lang = [];
        foreach ($files as $file) {
            if (!str_ends_with($file, '.php')) {
                throw new DomainException("unexpected_lang_file:{$file}");
            }
            $locale = pathinfo($file, PATHINFO_FILENAME);
            $resolved = PathGuard::resolveWithinRoot($realRoot, $blockSubPath . '/lang/' . $file, $allowedRoots);
            $loaded = require $resolved;
            if (!is_array($loaded)) {
                throw new DomainException("invalid_lang_file:{$file}");
            }
            $lang[$locale] = array_map('strval', $loaded);
        }

        return $lang;
    }

    /**
     * @param array<string, BlockSpec> $blocks
     * @param array<string, mixed> $themeply
     * @param array<string, array<string, mixed>> $assetEntries
     * @param list<CompatibilityEntry> $compatibility
     * @param array<string, string> $rootMap
     * @param array<string, array<string, mixed>>|null $themeAssets
     * @return array<string, array<string, mixed>>
     */
    private function compileThemes(
        ReleaseInputs $inputs,
        array $blocks,
        array $themeply,
        array &$assetEntries,
        array &$compatibility,
        array &$rootMap,
        ?array &$themeAssets = null,
    ): array {
        $themes = [];
        $themeAssets = [];

        foreach ($inputs->themes as $themeDir) {
            $realTheme = PathGuard::assertAllowedRoot($themeDir, $inputs->allowedRoots);
            $manifestPath = PathGuard::resolveWithinRoot($realTheme, 'theme.json', $inputs->allowedRoots);
            $manifest = $this->decodeJsonFile($manifestPath, 'invalid_theme_manifest');

            if (array_diff(array_keys($manifest), self::ALLOWED_THEME_KEYS) !== []) {
                throw new DomainException('invalid_theme_manifest:extra_keys');
            }

            $themeKey = $manifest['key'] ?? '';
            if (!is_string($themeKey) || !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $themeKey)) {
                throw new DomainException("invalid_theme_key:{$themeKey}");
            }
            if (isset($themes[$themeKey])) {
                throw new DomainException("duplicate_theme:{$themeKey}");
            }

            $parent = $manifest['parent'] ?? null;
            if ($parent !== null && !is_string($parent)) {
                throw new DomainException("invalid_theme_parent:{$themeKey}");
            }

            $tokens = $this->validateThemeTokens($manifest['tokens'] ?? [], $themeKey);
            $rootAlias = 'theme:' . $themeKey;
            $rootMap[$rootAlias] = $realTheme;

            $themeBlocks = $this->compileOverrideDirectory(
                $inputs,
                $realTheme,
                $rootAlias,
                $themeKey,
                'theme',
                $blocks,
                $assetEntries,
                $compatibility,
            );

            $themeCssContent = $this->buildThemeCss($themeply, $tokens);
            $themeCssSha = hash('sha256', $themeCssContent);
            $themeAssets[$themeKey] = [
                'key' => "theme:{$themeKey}@1",
                'id' => "theme:{$themeKey}",
                'version' => 1,
                'type' => 'text/css',
                'sha256' => $themeCssSha,
                'bytes' => strlen($themeCssContent),
                'inlineContent' => $themeCssContent,
                'fileName' => "theme-{$themeKey}-" . substr($themeCssSha, 0, 12) . '.css',
                'scope' => 'theme',
            ];

            $themes[$themeKey] = [
                'key' => $themeKey,
                'parent' => $parent,
                'defaults' => $manifest['defaults'] ?? [],
                'tokens' => $tokens,
                'blocks' => $themeBlocks,
            ];
        }

        foreach (array_keys($themes) as $themeKey) {
            BuildLayers::resolveSingleParent($themeKey, $themes);
        }

        ksort($themes, SORT_STRING);

        return $themes;
    }

    /**
     * @param array<string, mixed> $tokens
     * @return array<string, string>
     */
    private function validateThemeTokens(mixed $tokens, string $themeKey): array
    {
        if (!is_array($tokens)) {
            throw new DomainException("invalid_theme_tokens:{$themeKey}");
        }
        $clean = [];
        foreach ($tokens as $name => $value) {
            if (!is_string($name) || !preg_match('/^--site-[a-z0-9-]+$/', $name)) {
                throw new DomainException("invalid_theme_token_name:{$name}");
            }
            if (!is_string($value) || preg_match('/[{};<>]|url\s*\(/i', $value) === 1 || trim($value) === '') {
                throw new DomainException("invalid_theme_token_value:{$name}");
            }
            $clean[$name] = $value;
        }
        ksort($clean, SORT_STRING);

        return $clean;
    }

    /**
     * @param array<string, mixed> $themeply
     * @param array<string, string> $tokens
     */
    private function buildThemeCss(array $themeply, array $tokens): string
    {
        $baseCss = (string) file_get_contents($themeply['entryFile']);
        $lines = [":root{--accent:{$themeply['accent']}}"];
        if ($tokens !== []) {
            $decls = [];
            foreach ($tokens as $k => $v) {
                $decls[] = "{$k}:{$v}";
            }
            $lines[] = '[data-site]{' . implode(';', $decls) . '}';
        }

        return $baseCss . "\n" . implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, BlockSpec> $blocks
     * @param array<string, array<string, mixed>> $assetEntries
     * @param list<CompatibilityEntry> $compatibility
     * @param array<string, string> $rootMap
     * @return array<string, array<string, mixed>>
     */
    private function compileProjects(
        ReleaseInputs $inputs,
        array $blocks,
        array &$assetEntries,
        array &$compatibility,
        array &$rootMap,
    ): array {
        $projects = [];
        $siteIds = array_keys($inputs->projects);
        sort($siteIds, SORT_STRING);

        foreach ($siteIds as $siteId) {
            $projectRoot = PathGuard::assertAllowedRoot($inputs->projects[$siteId], $inputs->allowedRoots);
            $rootAlias = 'project:' . $siteId;
            $rootMap[$rootAlias] = $projectRoot;

            $projectBlocks = $this->compileOverrideDirectory(
                $inputs,
                $projectRoot,
                $rootAlias,
                'studio',
                'project',
                $blocks,
                $assetEntries,
                $compatibility,
                $siteId,
            );

            $projects[$siteId] = [
                'siteId' => $siteId,
                'blocks' => $projectBlocks,
            ];
        }

        return $projects;
    }

    /**
     * @param array<string, BlockSpec> $blocks
     * @param array<string, array<string, mixed>> $assetEntries
     * @param list<CompatibilityEntry> $compatibility
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function compileOverrideDirectory(
        ReleaseInputs $inputs,
        string $realRoot,
        string $rootAlias,
        string $expectedOwner,
        string $layerName,
        array $blocks,
        array &$assetEntries,
        array &$compatibility,
        ?string $siteId = null,
    ): array {
        $blocksRoot = $realRoot . DIRECTORY_SEPARATOR . 'blocks';
        $allFiles = PathGuard::scanFiles($blocksRoot, $realRoot, $inputs->allowedRoots);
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
            if (!isset($blocks[$blockKey])) {
                throw new DomainException("unknown_block_override:{$blockKey}");
            }
            $byBlock[$blockKey][] = $fileName;
        }

        $result = [];
        foreach ($byBlock as $blockKey => $files) {
            $spec = $blocks[$blockKey];
            if (!in_array('override.json', $files, true)) {
                throw new DomainException("missing_override_manifest:{$blockKey}");
            }

            $overrideRel = "blocks/{$blockKey}/override.json";
            $overridePath = PathGuard::resolveWithinRoot($realRoot, $overrideRel, $inputs->allowedRoots);
            $overrideJson = $this->decodeJsonFile($overridePath, 'invalid_override_manifest');

            $this->validateOverrideJson($overrideJson, $blockKey, $expectedOwner, $spec);

            $variant = $overrideJson['variant'];
            $templateFile = "{$variant}.blade.php";
            $templateRel = "blocks/{$blockKey}/{$templateFile}";
            $templateAbs = PathGuard::resolveWithinRoot($realRoot, $templateRel, $inputs->allowedRoots);
            $templateSource = (string) file_get_contents($templateAbs);
            TemplateGuard::assertSafeTemplate($templateSource, $templateRel);

            $allowedBlockFiles = ['override.json', $templateFile];
            $assetKeys = $this->resolveOverrideAssets(
                $inputs,
                $overrideJson,
                $spec,
                $variant,
                $realRoot,
                $blockKey,
                $siteId ?? $expectedOwner,
                $assetEntries,
                $allowedBlockFiles,
                $replacedList,
            );

            foreach ($files as $file) {
                if (!in_array($file, $allowedBlockFiles, true)) {
                    throw new DomainException("unexpected_override_file:blocks/{$blockKey}/{$file}");
                }
            }

            $compat = $this->runOverrideCompatibility(
                $inputs,
                $overrideJson,
                $overrideRel,
                $templateSource,
                $spec,
                $replacedList,
            );
            $compatibility[] = $compat;

            if (!$compat->compatible) {
                throw new DomainException((string) $compat->reason);
            }

            $logicalPrefix = $layerName === 'project'
                ? 'projects/' . $siteId . '/'
                : 'themes/' . $expectedOwner . '/';

            $result[$blockKey][$variant] = [
                'layer' => $layerName,
                'owner' => $expectedOwner,
                'rootAlias' => $rootAlias,
                'relativePath' => $templateRel,
                'path' => $logicalPrefix . $templateRel,
                'sourceHash' => hash('sha256', $templateSource),
                'viewContract' => (int) $overrideJson['viewContract'],
                'assetsReady' => true,
                'assetPolicy' => is_string($overrideJson['assets']) ? $overrideJson['assets'] : 'replace',
                'assetKeys' => $assetKeys,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $json
     */
    private function validateOverrideJson(array $json, string $blockKey, string $expectedOwner, BlockSpec $spec): void
    {
        if (array_diff(array_keys($json), self::ALLOWED_OVERRIDE_KEYS) !== []) {
            throw new DomainException("invalid_override_manifest:extra_keys:{$blockKey}");
        }

        foreach (['block', 'variant', 'owner', 'baseRelease', 'basePath', 'baseHash', 'viewContract', 'assets'] as $req) {
            if (!array_key_exists($req, $json)) {
                throw new DomainException("invalid_override_manifest:missing_{$req}:{$blockKey}");
            }
        }

        if ($json['block'] !== $blockKey || $json['owner'] !== $expectedOwner) {
            throw new DomainException("invalid_override_manifest:owner_or_block_mismatch:{$blockKey}");
        }
        if (!is_string($json['variant']) || !isset($spec->variants[$json['variant']])) {
            throw new DomainException("unknown_variant:{$json['variant']}");
        }
        if (!is_string($json['baseHash']) || !preg_match('/^[a-f0-9]{64}$/', $json['baseHash'])) {
            throw new DomainException("invalid_override_manifest:base_hash:{$blockKey}");
        }
        if (!is_int($json['viewContract'])) {
            throw new DomainException("invalid_override_manifest:view_contract:{$blockKey}");
        }
    }

    /**
     * @param array<string, mixed> $overrideJson
     * @param array<string, array<string, mixed>> $assetEntries
     * @param list<string> $allowedBlockFiles
     * @param list<string>|null $replacedList
     * @return list<string>
     */
    private function resolveOverrideAssets(
        ReleaseInputs $inputs,
        array $overrideJson,
        BlockSpec $spec,
        string $variant,
        string $realRoot,
        string $blockKey,
        string $scopeOwner,
        array &$assetEntries,
        array &$allowedBlockFiles,
        ?array &$replacedList = null,
    ): array {
        $replacedList = [];
        $policy = $overrideJson['assets'];
        $baseAssetKeys = array_map(static fn (array $a): string => $a['key'], $spec->baseCss);
        $variantAssetKeys = $spec->variants[$variant]['assetKeys'];

        if ($policy === 'inherit') {
            return $variantAssetKeys;
        }

        if (!is_array($policy) || !isset($policy['replace']) || !is_array($policy['replace'])) {
            throw new DomainException("invalid_override_assets:{$blockKey}");
        }

        $assetVersion = (int) ($overrideJson['assetVersion'] ?? 0);
        if ($assetVersion !== $spec->assetVersion) {
            throw new DomainException("asset_version_mismatch:{$blockKey}");
        }

        $resultingKeys = $baseAssetKeys;
        foreach ($policy['replace'] as $targetName => $cssFile) {
            $cleanFile = PathGuard::assertSafeRelativePath((string) $cssFile);
            if (str_contains($cleanFile, '/')) {
                throw new DomainException("invalid_override_assets:nested_path:{$cleanFile}");
            }
            $cssRel = "blocks/{$blockKey}/{$cleanFile}";
            $resolved = PathGuard::resolveWithinRoot($realRoot, $cssRel, $inputs->allowedRoots);
            $sha = hash_file('sha256', $resolved);
            $logicalId = "{$blockKey}:{$scopeOwner}-{$targetName}";
            $key = "{$logicalId}@{$assetVersion}";

            if (isset($assetEntries[$key]) && !hash_equals($assetEntries[$key]['sha256'], $sha)) {
                throw new DomainException("asset_version_conflict:{$key}");
            }

            $assetEntries[$key] = [
                'key' => $key,
                'id' => $logicalId,
                'version' => $assetVersion,
                'type' => 'text/css',
                'sha256' => $sha,
                'bytes' => filesize($resolved),
                'sourceFile' => $resolved,
                'fileName' => "{$scopeOwner}-" . str_replace('.', '-', $blockKey) . "-{$targetName}-" . substr($sha, 0, 12) . '.css',
                'scope' => $variant,
            ];
            $allowedBlockFiles[] = $cleanFile;
            $replacedList[] = $key;
            $resultingKeys[] = $key;
        }

        return array_values(array_unique($resultingKeys));
    }

    /**
     * @param array<string, mixed> $overrideJson
     * @param list<string> $replacedList
     */
    private function runOverrideCompatibility(
        ReleaseInputs $inputs,
        array $overrideJson,
        string $overrideRel,
        string $templateSource,
        BlockSpec $spec,
        array $replacedList,
    ): CompatibilityEntry {
        $variant = $overrideJson['variant'];
        $packageVariant = $spec->variants[$variant];
        $pkgRoot = $this->rootForPackage($inputs, $spec->owner);
        $currentBaseSource = (string) file_get_contents(
            PathGuard::resolveWithinRoot($pkgRoot, $packageVariant['relativePath'], $inputs->allowedRoots),
        );
        $baseRelease = (string) $overrideJson['baseRelease'];
        $prevSnapshot = $inputs->baseSnapshots[$baseRelease][$spec->key][$variant] ?? null;

        $previousBaseHash = is_array($prevSnapshot)
            ? ($prevSnapshot['baseHash'] ?? null)
            : ($baseRelease === $inputs->baseRelease ? $packageVariant['sourceHash'] : null);
        $previousBaseSource = is_array($prevSnapshot)
            ? ($prevSnapshot['source'] ?? null)
            : ($baseRelease === $inputs->baseRelease ? $currentBaseSource : null);

        $contractSnapshot = $inputs->baseSnapshots[$inputs->releaseId][$spec->key][$variant] ?? [];
        $requiredSlots = is_array($contractSnapshot['requiredSlots'] ?? null)
            ? $contractSnapshot['requiredSlots']
            : [];

        $descriptor = new OverrideDescriptor(
            block: $overrideJson['block'],
            variant: $variant,
            owner: $overrideJson['owner'],
            baseRelease: $baseRelease,
            basePath: $overrideJson['basePath'],
            baseHash: $overrideJson['baseHash'],
            viewContract: $overrideJson['viewContract'],
            assets: $overrideJson['assets'],
            overridePath: $overrideRel,
            templateSource: $templateSource,
            sourceHash: hash('sha256', $templateSource),
            assetVersion: (int) ($overrideJson['assetVersion'] ?? 1),
            declaredSlots: $overrideJson['requiredSlots'] ?? [],
            replacedAssets: $replacedList,
        );

        $contract = new ViewContract(
            block: $spec->key,
            variant: $variant,
            version: $spec->viewContract,
            requiredSlots: $requiredSlots,
            requiredInputs: $spec->publicData['required'] ?? [],
            currentBaseHash: $packageVariant['sourceHash'],
            currentBaseSource: $currentBaseSource,
            previousBaseHash: $previousBaseHash,
            previousBaseSource: $previousBaseSource,
            assetVersion: $spec->assetVersion,
            expectedAssets: $packageVariant['assetKeys'],
        );

        return $this->checkOverride->handle($descriptor, $contract);
    }

    private function rootForPackage(ReleaseInputs $inputs, string $composerName): string
    {
        foreach ($inputs->sources as $source) {
            if ($source->manifest->composerName === $composerName) {
                return PathGuard::assertAllowedRoot($source->root, $inputs->allowedRoots);
            }
        }

        throw new DomainException("unknown_package_root:{$composerName}");
    }

    /**
     * Precompiles every reachable template for both Public and Preview modes and verifies PHP tokens.
     *
     * @param array<string, BlockSpec> $blocks
     * @param array<string, array<string, mixed>> $themes
     * @param array<string, array<string, mixed>> $projects
     * @return array<string, array<string, string>>
     */
    private function warmBladeTemplates(
        ReleaseInputs $inputs,
        array $blocks,
        array $themes,
        array $projects,
    ): array {
        $resolvedRoots = [];
        foreach ($inputs->sources as $source) {
            $resolvedRoots['pkg:' . $source->manifest->composerName] = PathGuard::assertAllowedRoot($source->root, $inputs->allowedRoots);
        }
        foreach ($themes as $themeKey => $theme) {
            foreach ($inputs->themes as $themeDir) {
                $realTheme = PathGuard::assertAllowedRoot($themeDir, $inputs->allowedRoots);
                $manifest = $this->decodeJsonFile($realTheme . DIRECTORY_SEPARATOR . 'theme.json', 'invalid_theme_manifest');
                if (($manifest['key'] ?? null) === $themeKey) {
                    $resolvedRoots['theme:' . $themeKey] = $realTheme;
                }
            }
        }
        foreach ($inputs->projects as $siteId => $projDir) {
            $resolvedRoots['project:' . $siteId] = PathGuard::assertAllowedRoot($projDir, $inputs->allowedRoots);
        }

        $templates = [];
        foreach ($blocks as $spec) {
            foreach ($spec->variants as $entry) {
                $templates[] = $entry;
            }
        }
        foreach ($themes as $theme) {
            foreach ($theme['blocks'] ?? [] as $variants) {
                foreach ($variants as $entry) {
                    $templates[] = $entry;
                }
            }
        }
        foreach ($projects as $project) {
            foreach ($project['blocks'] ?? [] as $variants) {
                foreach ($variants as $entry) {
                    $templates[] = $entry;
                }
            }
        }

        $fs = new Filesystem();
        $compiler = new BladeCompiler($fs, $inputs->bladeCacheDir);
        $compiled = [];

        foreach ([RenderMode::Public, RenderMode::Preview] as $mode) {
            $relModeDir = $inputs->releaseId . '/' . $mode->value;
            $modeDir = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . $inputs->releaseId . DIRECTORY_SEPARATOR . $mode->value;
            if (!is_dir($modeDir)) {
                mkdir($modeDir, 0755, true);
            }
            $compiled[$mode->value] = [];

            foreach ($templates as $entry) {
                $abs = PathGuard::resolveWithinRoot(
                    $resolvedRoots[$entry['rootAlias']],
                    $entry['relativePath'],
                    $inputs->allowedRoots,
                );
                $expectedHash = $entry['sourceHash'];
                $actualSource = (string) file_get_contents($abs);
                if (!hash_equals($expectedHash, hash('sha256', $actualSource))) {
                    throw new DomainException("template_digest_mismatch:{$entry['path']}");
                }

                $id = sha1($inputs->releaseId . '|' . $mode->value . '|' . $entry['rootAlias'] . '|' . $entry['path'] . '|' . $expectedHash);
                $relFile = $relModeDir . '/' . $id . '.php';
                $target = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . $relFile;
                $php = "<?php /* release={$inputs->releaseId} mode={$mode->value} hash={$expectedHash} */ ?>\n"
                    . $compiler->compileString($actualSource);

                PhpToken::tokenize($php, TOKEN_PARSE);
                file_put_contents($target, $php);

                $compiled[$mode->value][$entry['rootAlias'] . ':' . $entry['path']] = $relFile;
            }
        }

        return $compiled;
    }

    /**
     * @param array<string, mixed> $themeply
     * @param array<string, array<string, mixed>> $themeAssets
     * @param array<string, array<string, mixed>> $assetEntries
     */
    private function writeReleaseManifest(
        ReleaseInputs $inputs,
        array $themeply,
        array $themeAssets,
        array $assetEntries,
    ): ReleaseAssets {
        if ($inputs->oldAssetsRequired && $inputs->previousRegistry !== null) {
            $this->verifyPreviousReleaseAssets($inputs->previousRegistry);
        }

        $releaseDir = $inputs->publicAssetsDir . DIRECTORY_SEPARATOR . $inputs->releaseId;
        if (!is_dir($releaseDir)) {
            mkdir($releaseDir, 0755, true);
        }

        $publicEntries = [];
        $resolvedEntries = [];

        foreach ($themeAssets as $themeKey => $entry) {
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            file_put_contents($releaseDir . DIRECTORY_SEPARATOR . $entry['fileName'], $entry['inlineContent']);
            unset($entry['inlineContent']);
            $entry['publicPath'] = $publicPath;
            $themeAssets[$themeKey] = $entry;
            $publicEntries[] = $this->toPublicAssetRecord($entry);
        }

        ksort($assetEntries, SORT_STRING);
        foreach ($assetEntries as $key => $entry) {
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            copy($entry['sourceFile'], $releaseDir . DIRECTORY_SEPARATOR . $entry['fileName']);
            unset($entry['sourceFile']);
            $entry['publicPath'] = $publicPath;
            $resolvedEntries[$key] = $entry;
            $publicEntries[] = $this->toPublicAssetRecord($entry);
        }

        $manifest = [
            'release' => $inputs->releaseId,
            'baseRelease' => $inputs->baseRelease,
            'profile' => $inputs->profile,
            'themeply' => [
                'package' => $themeply['package'],
                'commit' => $themeply['commit'],
                'lock' => $themeply['lock'],
                'export' => $themeply['export'],
                'sourceSha256' => $themeply['sourceSha256'],
            ],
            'assets' => $publicEntries,
            'javascript' => [],
        ];

        $manifestPath = $releaseDir . DIRECTORY_SEPARATOR . 'manifest.json';
        file_put_contents(
            $manifestPath,
            json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );

        return new ReleaseAssets(
            releaseId: $inputs->releaseId,
            baseRelease: $inputs->baseRelease,
            profile: $inputs->profile,
            themeply: $manifest['themeply'],
            themeAssets: $themeAssets,
            entries: $resolvedEntries,
            manifestRelativePath: $inputs->releaseId . '/manifest.json',
            publicAssetsDir: $inputs->publicAssetsDir,
            manifest: $manifest,
        );
    }

    private function verifyPreviousReleaseAssets(BlockRegistry $previous): void
    {
        $manifestFile = $previous->assets->manifestFilePath();
        if (!is_file($manifestFile)) {
            throw new DomainException("previous_release_assets_missing:{$previous->releaseId}");
        }
        $dir = dirname($manifestFile);
        foreach ($previous->assets->manifest['assets'] ?? [] as $asset) {
            $file = $dir . DIRECTORY_SEPARATOR . basename((string) $asset['publicPath']);
            if (!is_file($file) || !hash_equals((string) $asset['sha256'], (string) hash_file('sha256', $file))) {
                throw new DomainException("previous_release_assets_missing:{$previous->releaseId}:{$asset['id']}");
            }
        }
    }

    /**
     * Strips server paths so public/assets/<release>/manifest.json exposes only public asset metadata.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function toPublicAssetRecord(array $entry): array
    {
        return [
            'id' => $entry['id'],
            'version' => $entry['version'],
            'type' => $entry['type'],
            'sha256' => $entry['sha256'],
            'bytes' => $entry['bytes'],
            'publicPath' => $entry['publicPath'],
            'scope' => $entry['scope'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeRegistryCache(string $cacheFile, array $payload): void
    {
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $export = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($payload, true) . ";\n";
        file_put_contents($cacheFile, $export);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonFile(string $path, string $errorCode): array
    {
        try {
            $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException("{$errorCode}:{$path}");
        }

        if (!is_array($decoded)) {
            throw new DomainException("{$errorCode}:{$path}");
        }

        return $decoded;
    }
}
