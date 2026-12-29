<?php

declare(strict_types=1);

namespace FlexCMS\Render\Compiler;

use DomainException;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\BlockSpec;
use FlexCMS\Render\Data\CompatibilityEntry;
use FlexCMS\Render\Data\OverrideDescriptor;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Data\ViewContract;
use FlexCMS\Render\Internal\PathGuard;
use FlexCMS\Render\Internal\TemplateGuard;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Render\Themes\CheckOverride;

/**
 * Resolves themeply metadata, package/theme/project CSS and JS assets with hashing
 * and dependency closures, single-parent theme layers, and override compatibility checks.
 */
final class OverrideAssetResolver
{
    /** @var list<string> */
    private const array ALLOWED_OVERRIDE_KEYS = [
        'block',
        'variant',
        'owner',
        'baseRelease',
        'basePath',
        'baseHash',
        'baseDigest',
        'viewContract',
        'contractVersion',
        'assets',
        'assetVersion',
        'requiredSlots',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $assetEntries = [];

    /** @var array<string, array<string, mixed>> */
    private array $jsEntries = [];

    /** @var array<string, string> */
    private array $assetSourcePaths = [];

    /** @var array<string, list<string>> */
    private array $assetDependencies = [];

    /** @var list<string> */
    private array $orderedAssetKeys = [];

    /** @var list<string> */
    private array $orderedJsKeys = [];

    /** @var array<string, array<string, mixed>> */
    private array $themeAssets = [];

    /** @var array<string, array<string, array{assetKeys: list<string>, jsKeys: list<string>}>> */
    private array $variantAssets = [];

    /** @var list<CompatibilityEntry> */
    private array $compatibility = [];

    public function __construct(
        private readonly BlockDiscovery $discovery,
        private readonly CheckOverride $checkOverride = new CheckOverride,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function validateThemeply(ReleaseInputs $inputs): array
    {
        $cfg = $inputs->themeply;
        $packageJsonPath = $cfg['packageJsonPath'] ?? null;
        $distDir = $cfg['distDir'] ?? null;
        $exportKey = $cfg['export'] ?? './reset.css';

        if (! is_string($packageJsonPath) || ! is_file($packageJsonPath) || is_link($packageJsonPath)) {
            throw new DomainException('themeply_package_missing');
        }
        if (! is_string($distDir) || ! is_dir($distDir) || is_link($distDir)) {
            throw new DomainException('themeply_dist_missing');
        }

        $pkg = $this->discovery->decodeJsonFile($packageJsonPath, 'themeply_package_invalid');
        $exportTarget = $pkg['exports'][$exportKey] ?? null;
        if (! is_string($exportTarget)) {
            throw new DomainException("themeply_export_missing:{$exportKey}");
        }

        $relativeDist = ltrim(str_replace('./dist/', '', $exportTarget), './');
        $entryFile = PathGuard::resolveWithinRoot($distDir, $relativeDist, [$distDir]);
        $actualSha = hash_file('sha256', $entryFile);
        $expectedSha = $cfg['sourceSha256'] ?? null;

        if (! is_string($expectedSha) || $actualSha === false || ! hash_equals($expectedSha, $actualSha)) {
            throw new DomainException('themeply_source_mismatch');
        }

        $accent = $cfg['variants'][$inputs->profile] ?? null;
        if (! is_string($accent) || preg_match('/^#[0-9a-f]{3,8}$/i', $accent) !== 1) {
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
     * @param  list<string>  $assetList
     * @param  list<string>  $allowedRoots
     * @param  list<string>  $dependencies
     * @param  list<string>  $declaredAssetRelatives
     * @return list<array<string, mixed>>
     */
    public function registerPackageAssetList(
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
        array $dependencies,
        array &$declaredAssetRelatives,
    ): array {
        $isJs = $expectedExt === 'js';
        $entries = &$this->assetEntries;
        $orderedKeys = &$this->orderedAssetKeys;
        if ($isJs) {
            $entries = &$this->jsEntries;
            $orderedKeys = &$this->orderedJsKeys;
        }

        $result = [];
        foreach ($assetList as $assetRel) {
            $cleanRel = PathGuard::assertSafeRelativePath($assetRel);
            if (! str_ends_with(strtolower($cleanRel), '.'.$expectedExt)) {
                throw new DomainException("incompatible_asset_type:{$blockKey}:{$cleanRel}");
            }
            $pkgRel = $blockSubPath.'/'.$cleanRel;
            $resolved = PathGuard::resolveWithinRoot($realRoot, $pkgRel, $allowedRoots);
            $sha = hash_file('sha256', $resolved);
            if ($sha === false) {
                throw new DomainException("asset_hash_failed:{$pkgRel}");
            }
            $logicalId = $blockKey.':'.pathinfo($cleanRel, PATHINFO_FILENAME);
            $key = $logicalId.'@'.$assetVersion;

            if (isset($entries[$key]) && ! hash_equals($entries[$key]['sha256'], $sha)) {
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
                'fileName' => str_replace('.', '-', $blockKey).'-'.pathinfo($cleanRel, PATHINFO_FILENAME).'-'.substr($sha, 0, 12).'.'.$expectedExt,
                'scope' => $scopeName,
            ];
            if (! isset($entries[$key])) {
                $orderedKeys[] = $key;
            }
            $entries[$key] = $entry;
            $this->assetSourcePaths[$key] = $resolved;
            $this->assetDependencies[$key] = array_values(array_unique(array_merge($this->assetDependencies[$key] ?? [], $dependencies)));
            $declaredAssetRelatives[] = $cleanRel;
            $result[] = $entry;
        }

        return $result;
    }

    /**
     * Registers variant CSS and JS assets and verifies dependency closures.
     *
     * @param  array<string, mixed>  $variantCfg
     * @param  list<string>  $allowedRoots
     * @param  list<array<string, mixed>>  $baseCssEntries
     * @param  list<string>  $baseCssIds
     * @param  list<array<string, mixed>>  $baseJsEntries
     * @param  list<string>  $baseJsIds
     * @param  list<string>  $declaredAssetRelatives
     * @return array{0: list<string>, 1: list<string>}
     */
    public function registerVariantAssetLists(
        array $variantCfg,
        string $blockKey,
        string $variantName,
        int $assetVersion,
        string $rootAlias,
        string $realRoot,
        string $blockSubPath,
        array $allowedRoots,
        array $baseCssEntries,
        array $baseCssIds,
        array $baseJsEntries,
        array $baseJsIds,
        array &$declaredAssetRelatives,
    ): array {
        $variantCssEntries = $this->registerPackageAssetList(
            $variantCfg['css'] ?? [],
            $blockKey,
            $variantName,
            $assetVersion,
            'text/css',
            'css',
            $rootAlias,
            $realRoot,
            $blockSubPath,
            $allowedRoots,
            $baseCssIds,
            $declaredAssetRelatives,
        );

        $variantJsEntries = $this->registerPackageAssetList(
            $variantCfg['js'] ?? [],
            $blockKey,
            $variantName,
            $assetVersion,
            'application/javascript',
            'js',
            $rootAlias,
            $realRoot,
            $blockSubPath,
            $allowedRoots,
            $baseJsIds,
            $declaredAssetRelatives,
        );

        $assetKeys = array_merge(
            array_column($baseCssEntries, 'key'),
            array_column($variantCssEntries, 'key'),
        );
        $this->assertAssetDependencyClosure($assetKeys, $this->assetEntries, $blockKey);

        $jsKeys = array_merge(
            array_column($baseJsEntries, 'key'),
            array_column($variantJsEntries, 'key'),
        );
        $this->assertAssetDependencyClosure($jsKeys, $this->jsEntries, $blockKey);

        $this->variantAssets[$blockKey][$variantName] = [
            'assetKeys' => $assetKeys,
            'jsKeys' => $jsKeys,
        ];

        return [$assetKeys, $jsKeys];
    }

    /**
     * @param  array<string, BlockSpec>  $blocks
     * @param  array<string, mixed>  $themeply
     * @return array<string, array<string, mixed>>
     */
    public function compileThemes(ReleaseInputs $inputs, array $blocks, array $themeply): array
    {
        $themes = [];
        $seenKeys = [];
        $this->themeAssets = [];

        foreach ($inputs->themes as $themeDir) {
            $discovered = $this->discovery->discoverTheme($themeDir, $seenKeys);
            $themeKey = $discovered['key'];
            $manifest = $discovered['manifest'];

            $tokens = $this->validateThemeTokens($manifest['tokens'] ?? [], $themeKey);
            $themeBlocks = $this->compileOverrideDirectory(
                $inputs,
                $discovered['realTheme'],
                $discovered['rootAlias'],
                $themeKey,
                'theme',
                $blocks,
                null,
            );

            $themeCssContent = $this->buildThemeCss($themeply, $tokens);
            $themeCssSha = hash('sha256', $themeCssContent);
            $this->themeAssets[$themeKey] = [
                'key' => "theme:{$themeKey}@1",
                'id' => "theme:{$themeKey}",
                'version' => 1,
                'type' => 'text/css',
                'sha256' => $themeCssSha,
                'bytes' => strlen($themeCssContent),
                'inlineContent' => $themeCssContent,
                'fileName' => "theme-{$themeKey}-".substr($themeCssSha, 0, 12).'.css',
                'scope' => 'theme',
            ];

            $themes[$themeKey] = [
                'key' => $themeKey,
                'parent' => $discovered['parent'],
                'defaults' => $manifest['defaults'] ?? [],
                'tokens' => $tokens,
                'blocks' => $themeBlocks,
            ];
        }

        foreach (array_keys($themes) as $themeKey) {
            BuildLayers::resolveSingleParent($themeKey, $themes);
        }

        ksort($themes, SORT_STRING);
        ksort($this->themeAssets, SORT_STRING);

        return $themes;
    }

    /**
     * @param  array<string, BlockSpec>  $blocks
     * @return array<string, array<string, mixed>>
     */
    public function compileProjects(ReleaseInputs $inputs, array $blocks): array
    {
        $studio = [];

        foreach ($this->discovery->discoverStudio($inputs->studioDirectories()) as $discovered) {
            $siteId = $discovered['siteId'];
            $studioBlocks = $this->compileOverrideDirectory(
                $inputs,
                $discovered['realRoot'],
                $discovered['rootAlias'],
                'studio',
                'studio',
                $blocks,
                $siteId,
            );

            $studio[$siteId] = [
                'siteId' => $siteId,
                'blocks' => $studioBlocks,
            ];
        }

        return $studio;
    }

    /**
     * @return list<CompatibilityEntry>
     */
    public function compatibility(): array
    {
        return $this->compatibility;
    }

    /**
     * @return array{
     *     themeAssets: array<string, array<string, mixed>>,
     *     assetEntries: array<string, array<string, mixed>>,
     *     jsEntries: array<string, array<string, mixed>>,
     *     assetSourcePaths: array<string, string>,
     *     assetDependencies: array<string, list<string>>,
     *     orderedAssetKeys: list<string>,
     *     orderedJsKeys: list<string>
     * }
     */
    public function collectedAssets(): array
    {
        return [
            'themeAssets' => $this->themeAssets,
            'assetEntries' => $this->assetEntries,
            'jsEntries' => $this->jsEntries,
            'assetSourcePaths' => $this->assetSourcePaths,
            'assetDependencies' => $this->assetDependencies,
            'orderedAssetKeys' => $this->orderedAssetKeys,
            'orderedJsKeys' => $this->orderedJsKeys,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validateThemeTokens(mixed $tokens, string $themeKey): array
    {
        if (! is_array($tokens)) {
            throw new DomainException("invalid_theme_tokens:{$themeKey}");
        }
        $clean = [];
        foreach ($tokens as $name => $value) {
            if (! is_string($name) || preg_match('/^--site-[a-z0-9-]+$/', $name) !== 1) {
                throw new DomainException("invalid_theme_token_name:{$name}");
            }
            if (! is_string($value) || preg_match('/[{};<>]|url\s*\(/i', $value) === 1 || trim($value) === '') {
                throw new DomainException("invalid_theme_token_value:{$name}");
            }
            $clean[$name] = $value;
        }
        ksort($clean, SORT_STRING);

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $themeply
     * @param  array<string, string>  $tokens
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
            $lines[] = '[data-site]{'.implode(';', $decls).'}';
        }

        return $baseCss."\n".implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, BlockSpec>  $blocks
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function compileOverrideDirectory(
        ReleaseInputs $inputs,
        string $realRoot,
        string $rootAlias,
        string $expectedOwner,
        string $layerName,
        array $blocks,
        ?string $siteId,
    ): array {
        $byBlock = $this->discovery->scanOverrideBlocks($realRoot, $blocks);
        if ($byBlock === []) {
            return [];
        }

        $result = [];
        foreach ($byBlock as $blockKey => $files) {
            $spec = $blocks[$blockKey];
            $overrideRel = "blocks/{$blockKey}/override.json";
            $overridePath = PathGuard::resolveWithinRoot($realRoot, $overrideRel, $inputs->allowedRoots);
            $overrideJson = $this->discovery->decodeJsonFile($overridePath, 'invalid_override_manifest');

            $this->validateOverrideJson($overrideJson, $blockKey, $expectedOwner, $spec);

            $variant = $overrideJson['variant'];
            if (! is_string($variant)) {
                throw new DomainException("invalid_override_manifest:variant:{$blockKey}");
            }
            $templateFile = "{$variant}.blade.php";
            $templateRel = "blocks/{$blockKey}/{$templateFile}";
            $templateAbs = PathGuard::resolveWithinRoot($realRoot, $templateRel, $inputs->allowedRoots);
            $templateSource = (string) file_get_contents($templateAbs);
            TemplateGuard::assertSafeTemplate($templateSource, $templateRel);

            $allowedBlockFiles = ['override.json', $templateFile];
            $replacedList = [];
            $assetKeys = $this->resolveOverrideAssets(
                $inputs,
                $overrideJson,
                $spec,
                $variant,
                $rootAlias,
                $realRoot,
                $blockKey,
                $siteId ?? $expectedOwner,
                $allowedBlockFiles,
                $replacedList,
            );

            foreach ($files as $file) {
                if (! in_array($file, $allowedBlockFiles, true)) {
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
            );
            $this->compatibility[] = $compat;

            if (! $compat->compatible) {
                throw new DomainException((string) $compat->reason);
            }

            $logicalPrefix = $layerName === 'studio'
                ? 'studio/'.$siteId.'/'
                : 'themes/'.$expectedOwner.'/';

            $viewContract = (int) ($overrideJson['contractVersion'] ?? $overrideJson['viewContract']);

            $result[$blockKey][$variant] = [
                'layer' => $layerName,
                'owner' => $expectedOwner,
                'rootAlias' => $rootAlias,
                'relativePath' => $templateRel,
                'path' => $logicalPrefix.$templateRel,
                'sourceHash' => hash('sha256', $templateSource),
                'viewContract' => $viewContract,
                'assetsReady' => true,
                'assetPolicy' => is_string($overrideJson['assets']) ? $overrideJson['assets'] : 'replace',
                'assetKeys' => $assetKeys,
                'jsKeys' => $spec->variants[$variant]['jsKeys'] ?? $this->variantAssets[$blockKey][$variant]['jsKeys'] ?? [],
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function validateOverrideJson(array $json, string $blockKey, string $expectedOwner, BlockSpec $spec): void
    {
        if (array_diff(array_keys($json), self::ALLOWED_OVERRIDE_KEYS) !== []) {
            throw new DomainException("invalid_override_manifest:extra_keys:{$blockKey}");
        }

        foreach (['block', 'variant', 'owner', 'baseRelease', 'basePath', 'assets'] as $req) {
            if (! array_key_exists($req, $json)) {
                throw new DomainException("invalid_override_manifest:missing_{$req}:{$blockKey}");
            }
        }
        $baseDigest = $json['baseDigest'] ?? $json['baseHash'] ?? null;
        if ($baseDigest === null) {
            throw new DomainException("invalid_override_manifest:missing_baseHash:{$blockKey}");
        }
        $contractVersion = $json['contractVersion'] ?? $json['viewContract'] ?? null;
        if ($contractVersion === null) {
            throw new DomainException("invalid_override_manifest:missing_viewContract:{$blockKey}");
        }

        if ($json['block'] !== $blockKey || $json['owner'] !== $expectedOwner) {
            throw new DomainException("invalid_override_manifest:owner_or_block_mismatch:{$blockKey}");
        }
        if (! is_string($json['variant']) || ! array_key_exists($json['variant'], $spec->allowFallback)) {
            throw new DomainException("unknown_variant:{$json['variant']}");
        }
        if (! is_string($baseDigest) || preg_match('/^[a-f0-9]{64}$/', $baseDigest) !== 1) {
            throw new DomainException("invalid_override_manifest:base_hash:{$blockKey}");
        }
        if (! is_int($contractVersion)) {
            throw new DomainException("invalid_override_manifest:view_contract:{$blockKey}");
        }
    }

    /**
     * @param  array<string, mixed>  $overrideJson
     * @param  list<string>  $allowedBlockFiles
     * @param  list<string>  $replacedList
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
        array &$allowedBlockFiles,
        array &$replacedList,
    ): array {
        $replacedList = [];
        $policy = $overrideJson['assets'];
        $variantAssetKeys = $spec->variants[$variant]['assetKeys']
            ?? $this->variantAssets[$blockKey][$variant]['assetKeys']
            ?? array_column($spec->baseCss, 'key');

        if ($policy === 'inherit') {
            if (isset($overrideJson['assetVersion']) && (int) $overrideJson['assetVersion'] !== $spec->assetVersion) {
                throw new DomainException("asset_version_mismatch:{$blockKey}");
            }

            return $variantAssetKeys;
        }

        if (! is_array($policy) || ! isset($policy['replace']) || ! is_array($policy['replace']) || $policy['replace'] === []) {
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
            $entry = $this->assetEntries[$existingKey] ?? null;
            if (! is_array($entry)) {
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
            if (! isset($targetToKey[$targetName])) {
                if (isset($allVariantTargets[$targetName])) {
                    throw new DomainException("unsupported_replace_target:{$blockKey}:{$targetName}");
                }
                throw new DomainException("unknown_replace_target:{$blockKey}:{$targetName}");
            }

            $cleanFile = PathGuard::assertSafeRelativePath((string) $cssFile);
            if (str_contains($cleanFile, '/')) {
                throw new DomainException("invalid_override_assets:nested_path:{$cleanFile}");
            }
            if (! str_ends_with(strtolower($cleanFile), '.css')) {
                throw new DomainException("incompatible_asset_type:{$blockKey}:{$cleanFile}");
            }

            $cssRel = "blocks/{$blockKey}/{$cleanFile}";
            $resolved = PathGuard::resolveWithinRoot($realRoot, $cssRel, $inputs->allowedRoots);
            $sha = hash_file('sha256', $resolved);
            if ($sha === false) {
                throw new DomainException("asset_hash_failed:{$cssRel}");
            }
            $logicalId = "{$blockKey}:{$scopeOwner}-{$targetName}";
            $key = "{$logicalId}@{$assetVersion}";

            if (isset($this->assetEntries[$key]) && ! hash_equals($this->assetEntries[$key]['sha256'], $sha)) {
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
                'fileName' => "{$scopeOwner}-".str_replace('.', '-', $blockKey)."-{$targetName}-".substr($sha, 0, 12).'.css',
                'scope' => $variant,
            ];

            if (! isset($this->assetEntries[$key])) {
                $this->orderedAssetKeys[] = $key;
            }
            $this->assetEntries[$key] = $entry;
            $this->assetSourcePaths[$key] = $resolved;
            $this->assetDependencies[$key] = $this->assetDependencies[$oldKey] ?? [];
            $allowedBlockFiles[] = $cleanFile;
            $replacedList[] = $key;

            $pos = array_search($oldKey, $resultingKeys, true);
            if ($pos !== false) {
                $resultingKeys[$pos] = $key;
            }
        }

        $finalKeys = array_values(array_unique($resultingKeys));
        $this->assertAssetDependencyClosure($finalKeys, $this->assetEntries, $blockKey);

        return $finalKeys;
    }

    /**
     * Verifies that every asset's declared dependencies are satisfied earlier in the selected asset sequence.
     *
     * @param  list<string>  $selectedKeys
     * @param  array<string, array<string, mixed>>  $entries
     */
    private function assertAssetDependencyClosure(array $selectedKeys, array $entries, string $blockKey): void
    {
        $seenIds = [];
        foreach ($selectedKeys as $key) {
            $entry = $entries[$key] ?? null;
            if (! is_array($entry)) {
                throw new DomainException("assets_unavailable:{$key}");
            }
            foreach ($this->assetDependencies[$key] ?? [] as $depId) {
                if (! isset($seenIds[$depId])) {
                    throw new DomainException("missing_asset_dependency:{$blockKey}:{$entry['id']}:{$depId}");
                }
            }
            $seenIds[(string) $entry['id']] = true;
        }
    }

    /**
     * @param  array<string, mixed>  $overrideJson
     * @param  list<string>  $replacedList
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
        $packageVariant = $spec->variants[$variant] ?? null;
        $currentBaseSource = null;
        if (is_array($packageVariant)) {
            $pkgRoot = $this->discovery->rootForPackage($inputs, $spec->owner);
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
                && ! hash_equals($previousBaseHash, hash('sha256', $previousBaseSource))
            ) {
                throw new DomainException("base_snapshot_digest_mismatch:{$spec->key}:{$variant}");
            }
        } elseif ($inputs->previousRegistry instanceof BlockRegistry && $inputs->previousRegistry->releaseId === $baseRelease) {
            $prevBlock = $inputs->previousRegistry->blocks[$spec->key] ?? null;
            $prevVariant = $prevBlock?->variants[$variant] ?? null;
            if (is_array($prevVariant)) {
                $previousBaseHash = $prevVariant['sourceHash'] ?? null;
                $prevRoot = $inputs->previousRegistry->rootMap[$prevVariant['rootAlias']] ?? null;
                if (is_string($prevRoot) && is_dir($prevRoot)) {
                    $prevPath = PathGuard::resolveTrustedRelativeFile($prevRoot, $prevVariant['relativePath']);
                    $candidateSource = (string) file_get_contents($prevPath);
                    if (is_string($previousBaseHash) && ! hash_equals($previousBaseHash, hash('sha256', $candidateSource))) {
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
            baseHash: (string) ($overrideJson['baseDigest'] ?? $overrideJson['baseHash']),
            viewContract: (int) ($overrideJson['contractVersion'] ?? $overrideJson['viewContract']),
            assets: $overrideJson['assets'],
            overridePath: $overrideRel,
            templateSource: $templateSource,
            sourceHash: hash('sha256', $templateSource),
            assetVersion: (int) ($overrideJson['assetVersion'] ?? 1),
            declaredSlots: array_values(array_map('strval', $overrideJson['requiredSlots'] ?? [])),
            replacedAssets: $replacedList,
        );

        $expectedAssets = $packageVariant['assetKeys']
            ?? $this->variantAssets[$spec->key][$variant]['assetKeys']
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
            contractVariables: BlockDefinitionCompiler::contractVariablesFor($spec->publicData),
        );

        return $this->checkOverride->handle($descriptor, $contract);
    }
}
