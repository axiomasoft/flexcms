<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use DomainException;
use FilesystemIterator;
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
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Compiles trusted block definitions, themes, project overrides, CSS/JS manifests,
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
        private readonly BlockCompilePolicy $policy = new BlockCompilePolicy(),
    ) {}

    public function handle(ReleaseInputs $inputs): BlockRegistry
    {
        $this->validateInputs($inputs);
        $this->assertReleaseNotExists($inputs);

        if ($inputs->oldAssetsRequired) {
            if ($inputs->previousRegistry === null) {
                throw new DomainException('previous_release_assets_missing:previous_registry_required');
            }
            $this->verifyPreviousReleaseAssets($inputs->previousRegistry);
        }

        $themeply = $this->validateThemeply($inputs);

        $assetEntries = [];
        $jsEntries = [];
        $assetSourcePaths = [];
        $assetDependencies = [];
        $orderedAssetKeys = [];
        $orderedJsKeys = [];
        $rootMap = [];
        $compatibility = [];
        $variantAssets = [];

        $blocks = $this->compileSources(
            $inputs,
            $assetEntries,
            $jsEntries,
            $assetSourcePaths,
            $assetDependencies,
            $orderedAssetKeys,
            $orderedJsKeys,
            $rootMap,
            $variantAssets,
        );
        $themes = $this->compileThemes(
            $inputs,
            $blocks,
            $themeply,
            $assetEntries,
            $assetSourcePaths,
            $assetDependencies,
            $orderedAssetKeys,
            $compatibility,
            $rootMap,
            $themeAssets,
            $variantAssets,
        );
        $projects = $this->compileProjects(
            $inputs,
            $blocks,
            $assetEntries,
            $assetSourcePaths,
            $assetDependencies,
            $orderedAssetKeys,
            $compatibility,
            $rootMap,
            $variantAssets,
        );

        $nonce = bin2hex(random_bytes(6));
        $bladeTarget = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . $inputs->releaseId;
        $assetsTarget = $inputs->publicAssetsDir . DIRECTORY_SEPARATOR . $inputs->releaseId;
        $bladeStaging = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . '.staging-' . $inputs->releaseId . '-' . $nonce;
        $assetsStaging = $inputs->publicAssetsDir . DIRECTORY_SEPARATOR . '.staging-' . $inputs->releaseId . '-' . $nonce;
        $cacheStaging = $inputs->cacheFile . '.staging-' . $nonce;

        $movedBlade = false;
        $movedAssets = false;
        $movedCache = false;
        $lockHandle = null;

        try {
            $compiledViews = $this->warmBladeTemplates(
                $inputs,
                $blocks,
                $themes,
                $projects,
                $rootMap,
                $bladeStaging,
            );
            $releaseAssets = $this->writeReleaseManifest(
                $inputs,
                $themeply,
                $themeAssets,
                $assetEntries,
                $jsEntries,
                $assetSourcePaths,
                $assetDependencies,
                $orderedAssetKeys,
                $orderedJsKeys,
                $assetsStaging,
            );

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
            $this->writeRegistryCache($cacheStaging, $payload);

            // Verify staged artifacts before publishing atomically.
            $stagedRegistry = new BlockRegistry(
                releaseId: $inputs->releaseId,
                baseRelease: $inputs->baseRelease,
                profile: $inputs->profile,
                blocks: $blocks,
                themes: $themes,
                projects: $projects,
                assets: new ReleaseAssets(
                    releaseId: $releaseAssets->releaseId,
                    baseRelease: $releaseAssets->baseRelease,
                    profile: $releaseAssets->profile,
                    themeply: $releaseAssets->themeply,
                    themeAssets: $releaseAssets->themeAssets,
                    entries: $releaseAssets->entries,
                    manifestRelativePath: basename($assetsStaging) . '/manifest.json',
                    publicAssetsDir: $inputs->publicAssetsDir,
                    manifest: $releaseAssets->manifest,
                    jsEntries: $releaseAssets->jsEntries,
                ),
                compiledViews: $this->remapCompiledPathsForStaging($compiledViews, $inputs->releaseId, basename($bladeStaging)),
                compatibility: $compatibility,
                rootMap: $rootMap,
                bladeCacheDir: $inputs->bladeCacheDir,
                checksum: $checksum,
            );
            $stagedRegistry->verifyIntegrity();

            // Serialize publication across concurrent builders targeting the same registry or release targets.
            $lockHandle = $this->acquirePublishLock($inputs);
            $this->assertReleaseNotExists($inputs);

            if (!@rename($bladeStaging, $bladeTarget)) {
                throw new RuntimeException("release_write_failed:rename_blade:{$bladeTarget}");
            }
            $movedBlade = true;

            if (!@rename($assetsStaging, $assetsTarget)) {
                throw new RuntimeException("release_write_failed:rename_assets:{$assetsTarget}");
            }
            $movedAssets = true;

            $this->publishCacheFileNonOverwriting($cacheStaging, $inputs->cacheFile);
            $movedCache = true;
        } catch (Throwable $e) {
            if ($movedCache && is_file($inputs->cacheFile)) {
                @unlink($inputs->cacheFile);
            }
            if ($movedAssets && is_dir($assetsTarget)) {
                $this->removeDirectory($assetsTarget);
            }
            if ($movedBlade && is_dir($bladeTarget)) {
                $this->removeDirectory($bladeTarget);
            }
            @unlink($cacheStaging);
            $this->removeDirectory($assetsStaging);
            $this->removeDirectory($bladeStaging);

            throw $e;
        } finally {
            if (is_resource($lockHandle)) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
            }
        }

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

    private function assertReleaseNotExists(ReleaseInputs $inputs): void
    {
        $assetsDir = $inputs->publicAssetsDir . DIRECTORY_SEPARATOR . $inputs->releaseId;
        $bladeDir = $inputs->bladeCacheDir . DIRECTORY_SEPARATOR . $inputs->releaseId;

        if (file_exists($inputs->cacheFile) || is_dir($assetsDir) || is_dir($bladeDir)) {
            throw new DomainException("release_already_exists:{$inputs->releaseId}");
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
     * @param array<string, array<string, mixed>> $jsEntries
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
     * @param list<string> $orderedJsKeys
     * @param array<string, string> $rootMap
     * @return array<string, BlockSpec>
     */
    private function compileSources(
        ReleaseInputs $inputs,
        array &$assetEntries,
        array &$jsEntries,
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedAssetKeys,
        array &$orderedJsKeys,
        array &$rootMap,
        array &$variantAssets,
    ): array {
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
                    $jsEntries,
                    $assetSourcePaths,
                    $assetDependencies,
                    $orderedAssetKeys,
                    $orderedJsKeys,
                    $variantAssets,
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
     * @param array<string, array<string, mixed>> $jsEntries
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
     * @param list<string> $orderedJsKeys
     */
    private function compileBlockDefinition(
        ReleaseInputs $inputs,
        BlockPackageSource $source,
        string $realRoot,
        string $rootAlias,
        string $componentClass,
        array &$assetEntries,
        array &$jsEntries,
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedAssetKeys,
        array &$orderedJsKeys,
        array &$variantAssets,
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
        $childSlots = $raw['childSlots'] ?? [];
        if (!is_array($childSlots) || !array_is_list($childSlots)) {
            throw new DomainException("invalid_child_slots:{$key}");
        }
        foreach ($childSlots as $childSlot) {
            if (!is_string($childSlot) || preg_match('/^[a-z][a-z0-9-]*$/', $childSlot) !== 1) {
                throw new DomainException("invalid_child_slots:{$key}");
            }
        }
        $publicData = $raw['publicData'] ?? [];
        if (!is_array($publicData) || empty($publicData['required'])) {
            throw new DomainException("invalid_public_data:{$key}");
        }
        $reader = $publicData['reader'] ?? null;
        if (is_string($reader) && $inputs->profile !== 'store') {
            $policy = $this->policy;
            if ($policy->forbiddenNamespacePrefixes === [] && function_exists('app') && app()->bound(BlockCompilePolicy::class)) {
                $policy = app(BlockCompilePolicy::class);
            }
            if ($policy->isForbidden($reader)) {
                throw new DomainException("forbidden_store_dependency:{$reader}");
            }
        }

        $blockDir = $this->resolveBlockDirectory($componentClass, $source->namespacePrefix, $realRoot, $inputs->allowedRoots);
        $blockSubPath = ltrim(str_replace(DIRECTORY_SEPARATOR, '/', substr($blockDir, strlen($realRoot))), '/');

        $variants = [];
        $allowFallback = [];
        $requiredSlotsByVariant = [];
        $declaredViewRelatives = [];
        $declaredAssetRelatives = [];
        $assetVersion = (int) ($raw['assetVersion'] ?? 1);

        $baseCssEntries = $this->registerPackageAssetList(
            $raw['baseCss'] ?? [],
            $key,
            'base',
            $assetVersion,
            'text/css',
            'css',
            $rootAlias,
            $realRoot,
            $blockSubPath,
            $inputs->allowedRoots,
            $assetEntries,
            $assetSourcePaths,
            $assetDependencies,
            $orderedAssetKeys,
            [],
            $declaredAssetRelatives,
        );
        $baseCssIds = array_column($baseCssEntries, 'id');

        $baseJsEntries = $this->registerPackageAssetList(
            $raw['baseJs'] ?? [],
            $key,
            'base',
            $assetVersion,
            'application/javascript',
            'js',
            $rootAlias,
            $realRoot,
            $blockSubPath,
            $inputs->allowedRoots,
            $jsEntries,
            $assetSourcePaths,
            $assetDependencies,
            $orderedJsKeys,
            [],
            $declaredAssetRelatives,
        );
        $baseJsIds = array_column($baseJsEntries, 'id');

        $rawVariants = $raw['variants'] ?? [];
        if (!is_array($rawVariants) || !isset($rawVariants['default'])) {
            throw new DomainException("missing_default_variant:{$key}");
        }

        foreach ($rawVariants as $variantName => $variantCfg) {
            $variantName = (string) $variantName;
            $viewValue = $variantCfg['view'] ?? null;
            $canFallback = (bool) ($variantCfg['allowFallback'] ?? false);

            if (($viewValue === null || $viewValue === '') && $variantName === 'default') {
                throw new DomainException("missing_variant_view:{$key}:{$variantName}");
            }

            [$assetKeys, $jsKeys] = $this->registerVariantAssetLists(
                $variantCfg,
                $key,
                $variantName,
                $assetVersion,
                $rootAlias,
                $realRoot,
                $blockSubPath,
                $inputs->allowedRoots,
                $assetEntries,
                $jsEntries,
                $assetSourcePaths,
                $assetDependencies,
                $orderedAssetKeys,
                $orderedJsKeys,
                $baseCssEntries,
                $baseCssIds,
                $baseJsEntries,
                $baseJsIds,
                $declaredAssetRelatives,
            );
            $variantAssets[$key][$variantName] = [
                'assetKeys' => $assetKeys,
                'jsKeys' => $jsKeys,
            ];
            $allowFallback[$variantName] = $canFallback;

            if ($viewValue === null || $viewValue === '') {
                $explicitSlots = $variantCfg['requiredSlots'] ?? $raw['requiredSlots'] ?? null;
                if (is_array($explicitSlots)) {
                    $slots = array_values(array_unique(array_filter(array_map('strval', $explicitSlots), static fn (string $s): bool => $s !== '')));
                    if ($slots === []) {
                        throw new DomainException("missing_view_contract:{$key}:{$variantName}");
                    }
                    $requiredSlotsByVariant[$variantName] = $slots;
                }
                continue;
            }

            $viewRel = PathGuard::assertSafeRelativePath((string) $viewValue);
            $pkgRelView = $blockSubPath . '/' . $viewRel;
            $resolvedView = PathGuard::resolveWithinRoot($realRoot, $pkgRelView, $inputs->allowedRoots);
            $sourceCode = (string) file_get_contents($resolvedView);
            TemplateGuard::assertSafeTemplate($sourceCode, $pkgRelView);
            $declaredViewRelatives[] = $viewRel;

            $requiredSlots = $this->resolveVariantRequiredSlots(
                $raw,
                $variantCfg,
                $publicData,
                $sourceCode,
                $key,
                $variantName,
                $pkgRelView,
            );
            $requiredSlotsByVariant[$variantName] = $requiredSlots;

            $variants[$variantName] = [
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
                'jsKeys' => $jsKeys,
            ];
        }

        if (isset($requiredSlotsByVariant['default'])) {
            foreach (array_keys($allowFallback) as $variantName) {
                if (!isset($requiredSlotsByVariant[$variantName])) {
                    $requiredSlotsByVariant[$variantName] = $requiredSlotsByVariant['default'];
                }
            }
        }

        if (isset($raw['fallbackVariants']) && is_array($raw['fallbackVariants'])) {
            foreach ($raw['fallbackVariants'] as $fallbackKey => $fallbackFlag) {
                $name = is_int($fallbackKey) ? (string) $fallbackFlag : (string) $fallbackKey;
                $enabled = is_int($fallbackKey) ? true : (bool) $fallbackFlag;
                if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $name)) {
                    throw new DomainException("invalid_fallback_variant:{$key}:{$name}");
                }
                if (!isset($allowFallback[$name])) {
                    $allowFallback[$name] = $enabled;
                }
            }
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
            assetVersion: $assetVersion,
            baseJs: $baseJsEntries,
            requiredSlotsByVariant: $requiredSlotsByVariant,
            childSlots: $childSlots,
        );
    }

    /**
     * Registers variant CSS and JS assets and verifies dependency closures.
     *
     * @param array<string, mixed> $variantCfg
     * @param list<string> $allowedRoots
     * @param array<string, array<string, mixed>> $assetEntries
     * @param array<string, array<string, mixed>> $jsEntries
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
     * @param list<string> $orderedJsKeys
     * @param list<array<string, mixed>> $baseCssEntries
     * @param list<string> $baseCssIds
     * @param list<array<string, mixed>> $baseJsEntries
     * @param list<string> $baseJsIds
     * @param list<string> $declaredAssetRelatives
     * @return array{0: list<string>, 1: list<string>}
     */
    private function registerVariantAssetLists(
        array $variantCfg,
        string $key,
        string $variantName,
        int $assetVersion,
        string $rootAlias,
        string $realRoot,
        string $blockSubPath,
        array $allowedRoots,
        array &$assetEntries,
        array &$jsEntries,
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedAssetKeys,
        array &$orderedJsKeys,
        array $baseCssEntries,
        array $baseCssIds,
        array $baseJsEntries,
        array $baseJsIds,
        array &$declaredAssetRelatives,
    ): array {
        $variantCssEntries = $this->registerPackageAssetList(
            $variantCfg['css'] ?? [],
            $key,
            $variantName,
            $assetVersion,
            'text/css',
            'css',
            $rootAlias,
            $realRoot,
            $blockSubPath,
            $allowedRoots,
            $assetEntries,
            $assetSourcePaths,
            $assetDependencies,
            $orderedAssetKeys,
            $baseCssIds,
            $declaredAssetRelatives,
        );

        $variantJsEntries = $this->registerPackageAssetList(
            $variantCfg['js'] ?? [],
            $key,
            $variantName,
            $assetVersion,
            'application/javascript',
            'js',
            $rootAlias,
            $realRoot,
            $blockSubPath,
            $allowedRoots,
            $jsEntries,
            $assetSourcePaths,
            $assetDependencies,
            $orderedJsKeys,
            $baseJsIds,
            $declaredAssetRelatives,
        );

        $assetKeys = array_merge(
            array_column($baseCssEntries, 'key'),
            array_column($variantCssEntries, 'key'),
        );
        $this->assertAssetDependencyClosure($assetKeys, $assetEntries, $assetDependencies, $key);
        $jsKeys = array_merge(
            array_column($baseJsEntries, 'key'),
            array_column($variantJsEntries, 'key'),
        );
        $this->assertAssetDependencyClosure($jsKeys, $jsEntries, $assetDependencies, $key);

        return [$assetKeys, $jsKeys];
    }

    /**
     * Derives versioned required slots from the provider Definition and verifies the package template satisfies them.
     *
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $variantCfg
     * @param array<string, mixed> $publicData
     * @return list<string>
     */
    private function resolveVariantRequiredSlots(
        array $raw,
        array $variantCfg,
        array $publicData,
        string $templateSource,
        string $blockKey,
        string $variantName,
        string $pkgRelView,
    ): array {
        $entityVars = $this->contractVariablesFor($publicData);
        $explicit = $variantCfg['requiredSlots'] ?? $raw['requiredSlots'] ?? null;
        if (is_array($explicit)) {
            $slots = array_values(array_unique(array_filter(array_map('strval', $explicit), static fn (string $s): bool => $s !== '')));
            if ($slots === []) {
                throw new DomainException("missing_view_contract:{$blockKey}:{$variantName}");
            }
            $missingPkgSlots = TemplateGuard::missingRequiredSlots($templateSource, $slots, $entityVars);
            if ($missingPkgSlots !== []) {
                throw new DomainException('view_contract_mismatch:missing_required_slot:' . implode(',', $missingPkgSlots) . ':' . $pkgRelView);
            }

            return $slots;
        }

        $optionalData = array_flip(array_values(array_map('strval', $publicData['optional'] ?? [])));
        $slots = [];
        foreach (TemplateGuard::extractPropertiesForVariables($templateSource, $entityVars) as $prop) {
            if (!isset($optionalData[$prop])) {
                $slots[] = $prop;
            }
        }

        $slots = array_values(array_unique($slots));
        if ($slots === []) {
            throw new DomainException("missing_view_contract:{$blockKey}:{$variantName}");
        }

        return $slots;
    }

    /**
     * @param array<string, mixed> $publicData
     * @return list<string>
     */
    private function contractVariablesFor(array $publicData): array
    {
        $entityPrefix = isset($publicData['entityPrefix']) && is_string($publicData['entityPrefix']) && $publicData['entityPrefix'] !== ''
            ? $publicData['entityPrefix']
            : null;

        return $entityPrefix !== null ? [$entityPrefix] : ['view'];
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
     * @param list<string> $assetList
     * @param list<string> $allowedRoots
     * @param array<string, array<string, mixed>> $assetEntries
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedKeys
     * @param list<string> $dependencies
     * @param list<string> $declaredAssetRelatives
     * @return list<array<string, mixed>>
     */
    private function registerPackageAssetList(
        array $assetList,
        string $blockKey,
        string $scopeName,
        int $assetVersion,
        string $mimeType,
        string $expectedExt,
        string $rootAlias,
        string $realRoot,
        string $blockSubPath,
        array $allowedRoots,
        array &$assetEntries,
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedKeys,
        array $dependencies,
        array &$declaredAssetRelatives,
    ): array {
        $result = [];
        foreach ($assetList as $assetRel) {
            $cleanRel = PathGuard::assertSafeRelativePath((string) $assetRel);
            if (!str_ends_with(strtolower($cleanRel), '.' . $expectedExt)) {
                throw new DomainException("incompatible_asset_type:{$blockKey}:{$cleanRel}");
            }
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
                'type' => $mimeType,
                'sha256' => $sha,
                'bytes' => filesize($resolved),
                'rootAlias' => $rootAlias,
                'relativePath' => $pkgRel,
                'fileName' => str_replace('.', '-', $blockKey) . '-' . pathinfo($cleanRel, PATHINFO_FILENAME) . '-' . substr($sha, 0, 12) . '.' . $expectedExt,
                'scope' => $scopeName,
            ];
            if (!isset($assetEntries[$key])) {
                $orderedKeys[] = $key;
            }
            $assetEntries[$key] = $entry;
            $assetSourcePaths[$key] = $resolved;
            $assetDependencies[$key] = array_values(array_unique(array_merge($assetDependencies[$key] ?? [], $dependencies)));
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
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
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
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedAssetKeys,
        array &$compatibility,
        array &$rootMap,
        ?array &$themeAssets = null,
        array $variantAssets = [],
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
                $assetSourcePaths,
                $assetDependencies,
                $orderedAssetKeys,
                $compatibility,
                null,
                $variantAssets,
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
        ksort($themeAssets, SORT_STRING);

        return $themes;
    }

    /**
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
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
     * @param list<CompatibilityEntry> $compatibility
     * @param array<string, string> $rootMap
     * @return array<string, array<string, mixed>>
     */
    private function compileProjects(
        ReleaseInputs $inputs,
        array $blocks,
        array &$assetEntries,
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedAssetKeys,
        array &$compatibility,
        array &$rootMap,
        array $variantAssets = [],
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
                $assetSourcePaths,
                $assetDependencies,
                $orderedAssetKeys,
                $compatibility,
                $siteId,
                $variantAssets,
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
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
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
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedAssetKeys,
        array &$compatibility,
        ?string $siteId = null,
        array $variantAssets = [],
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
                $rootAlias,
                $realRoot,
                $blockKey,
                $siteId ?? $expectedOwner,
                $assetEntries,
                $assetSourcePaths,
                $assetDependencies,
                $orderedAssetKeys,
                $allowedBlockFiles,
                $replacedList,
                $variantAssets,
            );

            foreach ($files as $file) {
                if (!in_array($file, $allowedBlockFiles, true)) {
                    throw new DomainException("unexpected_override_file:blocks/{$blockKey}/{$file}");
                }
            }

            $compat = $this->runOverrideCompatibility(
                $inputs,
                $overrideJson,
                $templateRel,
                $templateSource,
                $spec,
                $replacedList,
                $variantAssets,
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
                'jsKeys' => $spec->variants[$variant]['jsKeys'] ?? $variantAssets[$blockKey][$variant]['jsKeys'] ?? [],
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
        if (!is_string($json['variant']) || !array_key_exists($json['variant'], $spec->allowFallback)) {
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
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
     * @param list<string> $allowedBlockFiles
     * @param list<string>|null $replacedList
     * @return list<string>
     */
    private function resolveOverrideAssets(
        ReleaseInputs $inputs,
        array $overrideJson,
        BlockSpec $spec,
        string $variant,
        string $rootAlias,
        string $realRoot,
        string $blockKey,
        string $scopeOwner,
        array &$assetEntries,
        array &$assetSourcePaths,
        array &$assetDependencies,
        array &$orderedAssetKeys,
        array &$allowedBlockFiles,
        ?array &$replacedList = null,
        array $variantAssets = [],
    ): array {
        $replacedList = [];
        $policy = $overrideJson['assets'];
        $variantAssetKeys = $spec->variants[$variant]['assetKeys']
            ?? $variantAssets[$blockKey][$variant]['assetKeys']
            ?? array_column($spec->baseCss, 'key');

        if ($policy === 'inherit') {
            if (isset($overrideJson['assetVersion']) && (int) $overrideJson['assetVersion'] !== $spec->assetVersion) {
                throw new DomainException("asset_version_mismatch:{$blockKey}");
            }

            return $variantAssetKeys;
        }

        if (!is_array($policy) || !isset($policy['replace']) || !is_array($policy['replace']) || $policy['replace'] === []) {
            throw new DomainException("invalid_override_assets:{$blockKey}");
        }

        $assetVersion = (int) ($overrideJson['assetVersion'] ?? 0);
        if ($assetVersion !== $spec->assetVersion) {
            throw new DomainException("asset_version_mismatch:{$blockKey}");
        }

        // Map replaceable variant-scoped target names (never shared base dependencies like "list").
        $allVariantTargets = [];
        $targetToKey = [];
        foreach ($variantAssetKeys as $existingKey) {
            $entry = $assetEntries[$existingKey] ?? null;
            if (!is_array($entry)) {
                continue;
            }
            $short = substr((string) $entry['id'], strlen($blockKey) + 1);
            $allVariantTargets[$short] = $existingKey;
            if (($entry['scope'] ?? null) === $variant) {
                $targetToKey[$short] = $existingKey;
            }
        }

        $resultingKeys = $variantAssetKeys;
        foreach ($policy['replace'] as $targetName => $cssFile) {
            $targetName = (string) $targetName;
            if (!isset($targetToKey[$targetName])) {
                if (isset($allVariantTargets[$targetName])) {
                    throw new DomainException("unsupported_replace_target:{$blockKey}:{$targetName}");
                }
                throw new DomainException("unknown_replace_target:{$blockKey}:{$targetName}");
            }

            $cleanFile = PathGuard::assertSafeRelativePath((string) $cssFile);
            if (str_contains($cleanFile, '/')) {
                throw new DomainException("invalid_override_assets:nested_path:{$cleanFile}");
            }
            if (!str_ends_with(strtolower($cleanFile), '.css')) {
                throw new DomainException("incompatible_asset_type:{$blockKey}:{$cleanFile}");
            }

            $cssRel = "blocks/{$blockKey}/{$cleanFile}";
            $resolved = PathGuard::resolveWithinRoot($realRoot, $cssRel, $inputs->allowedRoots);
            $sha = hash_file('sha256', $resolved);
            $logicalId = "{$blockKey}:{$scopeOwner}-{$targetName}";
            $key = "{$logicalId}@{$assetVersion}";

            if (isset($assetEntries[$key]) && !hash_equals($assetEntries[$key]['sha256'], $sha)) {
                throw new DomainException("asset_version_conflict:{$key}");
            }

            $oldKey = $targetToKey[$targetName];
            $entry = [
                'key' => $key,
                'id' => $logicalId,
                'version' => $assetVersion,
                'type' => 'text/css',
                'sha256' => $sha,
                'bytes' => filesize($resolved),
                'rootAlias' => $rootAlias,
                'relativePath' => $cssRel,
                'fileName' => "{$scopeOwner}-" . str_replace('.', '-', $blockKey) . "-{$targetName}-" . substr($sha, 0, 12) . '.css',
                'scope' => $variant,
            ];

            if (!isset($assetEntries[$key])) {
                $orderedAssetKeys[] = $key;
            }
            $assetEntries[$key] = $entry;
            $assetSourcePaths[$key] = $resolved;
            $assetDependencies[$key] = $assetDependencies[$oldKey] ?? [];
            $allowedBlockFiles[] = $cleanFile;
            $replacedList[] = $key;

            $pos = array_search($oldKey, $resultingKeys, true);
            if ($pos !== false) {
                $resultingKeys[$pos] = $key;
            }
        }

        $finalKeys = array_values(array_unique($resultingKeys));
        $this->assertAssetDependencyClosure($finalKeys, $assetEntries, $assetDependencies, $blockKey);

        return $finalKeys;
    }

    /**
     * Verifies that every asset's declared dependencies are satisfied earlier in the selected asset sequence.
     *
     * @param list<string> $selectedKeys
     * @param array<string, array<string, mixed>> $entries
     * @param array<string, list<string>> $dependencies
     */
    private function assertAssetDependencyClosure(
        array $selectedKeys,
        array $entries,
        array $dependencies,
        string $blockKey,
    ): void {
        $seenIds = [];
        foreach ($selectedKeys as $key) {
            $entry = $entries[$key] ?? null;
            if (!is_array($entry)) {
                throw new DomainException("assets_unavailable:{$key}");
            }
            foreach ($dependencies[$key] ?? [] as $depId) {
                if (!isset($seenIds[$depId])) {
                    throw new DomainException("missing_asset_dependency:{$blockKey}:{$entry['id']}:{$depId}");
                }
            }
            $seenIds[(string) $entry['id']] = true;
        }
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
        array $variantAssets = [],
    ): CompatibilityEntry {
        $variant = $overrideJson['variant'];
        $packageVariant = $spec->variants[$variant] ?? null;
        $currentBaseSource = null;
        if (is_array($packageVariant)) {
            $pkgRoot = $this->rootForPackage($inputs, $spec->owner);
            $currentBaseSource = (string) file_get_contents(
                PathGuard::resolveWithinRoot($pkgRoot, $packageVariant['relativePath'], $inputs->allowedRoots),
            );
        }
        $baseRelease = (string) $overrideJson['baseRelease'];
        $prevSnapshot = $inputs->baseSnapshots[$baseRelease][$spec->key][$variant] ?? null;

        $previousBaseHash = null;
        $previousBaseSource = null;
        if (is_array($prevSnapshot)) {
            $previousBaseHash = $prevSnapshot['baseHash'] ?? null;
            $previousBaseSource = $prevSnapshot['source'] ?? null;
            if (
                is_string($previousBaseHash)
                && is_string($previousBaseSource)
                && !hash_equals($previousBaseHash, hash('sha256', $previousBaseSource))
            ) {
                throw new DomainException("base_snapshot_digest_mismatch:{$spec->key}:{$variant}");
            }
        } elseif ($inputs->previousRegistry !== null && $inputs->previousRegistry->releaseId === $baseRelease) {
            $prevBlock = $inputs->previousRegistry->blocks[$spec->key] ?? null;
            $prevVariant = $prevBlock?->variants[$variant] ?? null;
            if (is_array($prevVariant)) {
                $previousBaseHash = $prevVariant['sourceHash'] ?? null;
                $prevRoot = $inputs->previousRegistry->rootMap[$prevVariant['rootAlias']] ?? null;
                if (is_string($prevRoot) && is_dir($prevRoot)) {
                    $prevPath = PathGuard::resolveTrustedRelativeFile($prevRoot, $prevVariant['relativePath']);
                    $candidateSource = (string) file_get_contents($prevPath);
                    if (is_string($previousBaseHash) && !hash_equals($previousBaseHash, hash('sha256', $candidateSource))) {
                        throw new DomainException("registry_source_drift:{$prevVariant['relativePath']}");
                    }
                    $previousBaseSource = $candidateSource;
                }
            }
        }

        $contractSnapshot = $inputs->baseSnapshots[$inputs->releaseId][$spec->key][$variant] ?? [];
        $snapshotSlots = is_array($contractSnapshot['requiredSlots'] ?? null)
            ? array_values(array_map('strval', $contractSnapshot['requiredSlots']))
            : [];
        $requiredSlots = array_values(array_unique(array_merge(
            $spec->requiredSlotsFor($variant),
            $snapshotSlots,
        )));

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
            declaredSlots: array_values(array_map('strval', $overrideJson['requiredSlots'] ?? [])),
            replacedAssets: $replacedList,
        );

        $expectedAssets = $packageVariant['assetKeys']
            ?? $variantAssets[$spec->key][$variant]['assetKeys']
            ?? array_column($spec->baseCss, 'key');

        $contract = new ViewContract(
            block: $spec->key,
            variant: $variant,
            version: $spec->viewContract,
            requiredSlots: $requiredSlots,
            requiredInputs: $spec->publicData['required'] ?? [],
            currentBaseHash: is_array($packageVariant) ? $packageVariant['sourceHash'] : null,
            currentBaseSource: $currentBaseSource,
            previousBaseHash: $previousBaseHash,
            previousBaseSource: $previousBaseSource,
            assetVersion: $spec->assetVersion,
            expectedAssets: $expectedAssets,
            expectedBasePath: is_array($packageVariant) ? $packageVariant['relativePath'] : null,
            contractVariables: $this->contractVariablesFor($spec->publicData),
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
     * Precompiles every reachable template into staging for both Public and Preview modes and verifies PHP tokens.
     *
     * @param array<string, BlockSpec> $blocks
     * @param array<string, array<string, mixed>> $themes
     * @param array<string, array<string, mixed>> $projects
     * @param array<string, string> $rootMap
     * @return array<string, array<string, array{path: string, sha256: string, bytes: int}>>
     */
    private function warmBladeTemplates(
        ReleaseInputs $inputs,
        array $blocks,
        array $themes,
        array $projects,
        array $rootMap,
        string $bladeStaging,
    ): array {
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
            $stagingModeDir = $bladeStaging . DIRECTORY_SEPARATOR . $mode->value;
            $this->ensureDirectory($stagingModeDir);
            $compiled[$mode->value] = [];

            foreach ($templates as $entry) {
                $abs = PathGuard::resolveWithinRoot(
                    $rootMap[$entry['rootAlias']],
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
                $target = $stagingModeDir . DIRECTORY_SEPARATOR . $id . '.php';
                $php = "<?php /* release={$inputs->releaseId} mode={$mode->value} hash={$expectedHash} */ ?>\n"
                    . $compiler->compileString($actualSource);

                PhpToken::tokenize($php, TOKEN_PARSE);
                $this->writeCheckedFile($target, $php);

                $compiled[$mode->value][$entry['rootAlias'] . ':' . $entry['path']] = [
                    'path' => $relFile,
                    'sha256' => hash('sha256', $php),
                    'bytes' => strlen($php),
                ];
            }
        }

        return $compiled;
    }

    /**
     * @param array<string, mixed> $themeply
     * @param array<string, array<string, mixed>> $themeAssets
     * @param array<string, array<string, mixed>> $assetEntries
     * @param array<string, array<string, mixed>> $jsEntries
     * @param array<string, string> $assetSourcePaths
     * @param array<string, list<string>> $assetDependencies
     * @param list<string> $orderedAssetKeys
     * @param list<string> $orderedJsKeys
     */
    private function writeReleaseManifest(
        ReleaseInputs $inputs,
        array $themeply,
        array $themeAssets,
        array $assetEntries,
        array $jsEntries,
        array $assetSourcePaths,
        array $assetDependencies,
        array $orderedAssetKeys,
        array $orderedJsKeys,
        string $assetsStaging,
    ): ReleaseAssets {
        $this->ensureDirectory($assetsStaging);

        $publicEntries = [];
        $resolvedEntries = [];
        $order = 0;

        foreach ($themeAssets as $themeKey => $entry) {
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            $targetFile = $assetsStaging . DIRECTORY_SEPARATOR . $entry['fileName'];
            $this->writeCheckedFile($targetFile, $entry['inlineContent'], $entry['sha256']);
            unset($entry['inlineContent']);
            $entry['publicPath'] = $publicPath;
            $entry['order'] = $order++;
            $entry['dependencies'] = [];
            $themeAssets[$themeKey] = $entry;
            $publicEntries[] = $this->toPublicAssetRecord($entry);
        }

        foreach ($orderedAssetKeys as $key) {
            $entry = $assetEntries[$key];
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            $targetFile = $assetsStaging . DIRECTORY_SEPARATOR . $entry['fileName'];
            $this->copyCheckedFile($assetSourcePaths[$key], $targetFile, $entry['sha256'], (int) $entry['bytes']);
            $entry['publicPath'] = $publicPath;
            $entry['order'] = $order++;
            $entry['dependencies'] = $assetDependencies[$key] ?? [];
            $resolvedEntries[$key] = $entry;
            $publicEntries[] = $this->toPublicAssetRecord($entry);
        }

        $publicJsEntries = [];
        $resolvedJsEntries = [];
        $jsOrder = 0;
        foreach ($orderedJsKeys as $key) {
            $entry = $jsEntries[$key];
            $publicPath = "/assets/{$inputs->releaseId}/{$entry['fileName']}";
            $targetFile = $assetsStaging . DIRECTORY_SEPARATOR . $entry['fileName'];
            $this->copyCheckedFile($assetSourcePaths[$key], $targetFile, $entry['sha256'], (int) $entry['bytes']);
            $entry['publicPath'] = $publicPath;
            $entry['order'] = $jsOrder++;
            $entry['dependencies'] = $assetDependencies[$key] ?? [];
            $resolvedJsEntries[$key] = $entry;
            $publicJsEntries[] = $this->toPublicAssetRecord($entry);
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
            'javascript' => $publicJsEntries,
        ];

        $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $manifestPath = $assetsStaging . DIRECTORY_SEPARATOR . 'manifest.json';
        $this->writeCheckedFile($manifestPath, $manifestJson);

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
            jsEntries: $resolvedJsEntries,
        );
    }

    private function verifyPreviousReleaseAssets(BlockRegistry $previous): void
    {
        try {
            $previous->verifyIntegrity();
        } catch (DomainException $e) {
            throw new DomainException("previous_release_assets_missing:{$previous->releaseId}:{$e->getMessage()}", 0, $e);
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
            'order' => $entry['order'],
            'dependencies' => $entry['dependencies'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeRegistryCache(string $cacheFile, array $payload): void
    {
        $this->ensureDirectory(dirname($cacheFile));
        $export = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($payload, true) . ";\n";
        $this->writeCheckedFile($cacheFile, $export);
    }

    /**
     * Acquires an exclusive cross-process publish lock for the target registry file.
     *
     * @return resource
     */
    private function acquirePublishLock(ReleaseInputs $inputs)
    {
        $cacheDir = dirname($inputs->cacheFile);
        $this->ensureDirectory($cacheDir);
        $realCacheDir = realpath($cacheDir) ?: $cacheDir;
        $lockKey = hash('sha256', $realCacheDir . '|' . basename($inputs->cacheFile));
        $lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flexcms-publish-' . $lockKey . '.lock';
        $handle = @fopen($lockPath, 'c+');
        if (!is_resource($handle)) {
            throw new RuntimeException("release_write_failed:lock_open:{$lockPath}");
        }
        if (!@flock($handle, LOCK_EX)) {
            @fclose($handle);
            throw new RuntimeException("release_write_failed:lock_acquire:{$lockPath}");
        }

        return $handle;
    }

    private function publishCacheFileNonOverwriting(string $cacheStaging, string $cacheTarget): void
    {
        if (@link($cacheStaging, $cacheTarget)) {
            @unlink($cacheStaging);
            return;
        }

        if (file_exists($cacheTarget)) {
            throw new DomainException("release_already_exists:{$cacheTarget}");
        }

        if (!@rename($cacheStaging, $cacheTarget)) {
            throw new RuntimeException("release_write_failed:rename_cache:{$cacheTarget}");
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("release_write_failed:mkdir:{$dir}");
        }
    }

    private function writeCheckedFile(string $target, string $contents, ?string $expectedSha = null): void
    {
        $written = @file_put_contents($target, $contents);
        if ($written === false || $written !== strlen($contents)) {
            throw new RuntimeException("release_write_failed:write:{$target}");
        }
        if ($expectedSha !== null) {
            $actual = hash_file('sha256', $target);
            if ($actual === false || !hash_equals($expectedSha, $actual)) {
                throw new RuntimeException("release_write_failed:digest:{$target}");
            }
        }
    }

    private function copyCheckedFile(string $source, string $target, string $expectedSha, int $expectedBytes): void
    {
        if (!@copy($source, $target)) {
            throw new RuntimeException("release_write_failed:copy:{$target}");
        }
        $actualBytes = @filesize($target);
        $actualSha = @hash_file('sha256', $target);
        if ($actualBytes !== $expectedBytes || $actualSha === false || !hash_equals($expectedSha, $actualSha)) {
            throw new RuntimeException("release_write_failed:verify_copy:{$target}");
        }
    }

    /**
     * @param array<string, array<string, array{path: string, sha256: string, bytes: int}>> $compiledViews
     * @return array<string, array<string, array{path: string, sha256: string, bytes: int}>>
     */
    private function remapCompiledPathsForStaging(array $compiledViews, string $releaseId, string $stagingDirName): array
    {
        $prefix = $releaseId . '/';
        $remapped = [];
        foreach ($compiledViews as $mode => $entries) {
            foreach ($entries as $key => $meta) {
                $meta['path'] = $stagingDirName . '/' . substr($meta['path'], strlen($prefix));
                $remapped[$mode][$key] = $meta;
            }
        }

        return $remapped;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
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
