<?php

declare(strict_types=1);

namespace Flex\Render\Compiler;

use DomainException;
use Flex\Render\BlockCompilePolicy;
use Flex\Render\Blocks\Block;
use Flex\Render\Data\BlockPackageSource;
use Flex\Render\Data\BlockSpec;
use Flex\Render\Data\ReleaseInputs;
use Flex\Render\Enums\BlockProfile;
use Flex\Render\Internal\PathGuard;
use Flex\Render\Internal\TemplateGuard;

/**
 * Validates block Definition.php schemas, slots, variants, capabilities,
 * BlockCompilePolicy constraints, and Blade templates into BlockSpec records.
 */
final readonly class BlockDefinitionCompiler
{
    public function __construct(
        private BlockDiscovery $discovery,
        private OverrideAssetResolver $assets,
        private BlockCompilePolicy $policy,
    ) {}

    public static function acceptsKey(string $key): bool
    {
        return preg_match('/^[a-z0-9-]+\.[a-z0-9-]+$/', $key) === 1;
    }

    /**
     * Compiles all discovered package sources into a key-sorted map of BlockSpec instances.
     *
     * @param  list<array{source: BlockPackageSource, realRoot: string, rootAlias: string}>  $discoveredSources
     * @return array<string, BlockSpec>
     */
    public function compileAll(ReleaseInputs $inputs, array $discoveredSources): array
    {
        $blocks = [];

        foreach ($discoveredSources as $entry) {
            $source = $entry['source'];
            $realRoot = $entry['realRoot'];
            $rootAlias = $entry['rootAlias'];

            foreach ($source->manifest->components as $componentClass) {
                $spec = $this->compileOne($inputs, $source, $realRoot, $rootAlias, $componentClass);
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
     * @param  array<string, mixed>  $publicData
     * @return list<string>
     */
    public static function contractVariablesFor(array $publicData): array
    {
        $entityPrefix = isset($publicData['entityPrefix']) && is_string($publicData['entityPrefix']) && $publicData['entityPrefix'] !== ''
            ? $publicData['entityPrefix']
            : null;

        return $entityPrefix !== null ? [$entityPrefix] : ['view'];
    }

    private function compileOne(
        ReleaseInputs $inputs,
        BlockPackageSource $source,
        string $realRoot,
        string $rootAlias,
        string $componentClass,
    ): BlockSpec {
        if (! str_starts_with($componentClass, $source->namespacePrefix)) {
            throw new DomainException("foreign_component_namespace:{$componentClass}");
        }
        if (! class_exists($componentClass) || ! method_exists($componentClass, 'describe')) {
            throw new DomainException("missing_definition:{$componentClass}");
        }

        /** @var Block|array<string, mixed> $definition An array comes from a package that does not depend on the renderer. */
        $definition = $componentClass::describe();
        $raw = $definition instanceof Block ? $definition->toArray() : $definition;
        $key = $raw['key'] ?? '';
        if (! is_string($key) || ! self::acceptsKey($key)) {
            throw new DomainException("invalid_block_key:{$key}");
        }

        $schemaVersion = (int) ($raw['schemaVersion'] ?? 0);
        $viewContract = (int) ($raw['viewContract'] ?? 0);
        if ($schemaVersion < 1 || $viewContract < 1) {
            throw new DomainException("invalid_block_version:{$key}");
        }

        $allowedSlots = $this->normalizeSlots($raw, $key);
        $childSlots = $this->validateChildSlots($raw, $key);
        $publicData = $this->validatePublicData($raw, $inputs->profile, $key);

        $blockDir = $this->discovery->resolveBlockDirectory($componentClass, $source->namespacePrefix, $realRoot);
        $blockSubPath = ltrim(str_replace(DIRECTORY_SEPARATOR, '/', substr($blockDir, strlen($realRoot))), '/');

        $assetVersion = (int) ($raw['assetVersion'] ?? 1);
        $declaredAssetRelatives = [];

        $baseCssEntries = $this->assets->registerPackageAssetList(
            $raw['baseCss'] ?? (is_file($blockDir.'/assets/default.css') ? ['assets/default.css'] : []),
            $key,
            'base',
            $assetVersion,
            'text/css',
            'css',
            $rootAlias,
            $realRoot,
            $blockSubPath,
            $inputs->allowedRoots,
            [],
            $declaredAssetRelatives,
        );
        $baseCssIds = array_column($baseCssEntries, 'id');

        $baseJsEntries = $this->assets->registerPackageAssetList(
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
            [],
            $declaredAssetRelatives,
        );
        $baseJsIds = array_column($baseJsEntries, 'id');

        $rawVariants = $raw['variants'] ?? [];
        if (! is_array($rawVariants) || ! isset($rawVariants['default'])) {
            throw new DomainException("missing_default_variant:{$key}");
        }

        $variants = [];
        $allowFallback = [];
        $requiredSlotsByVariant = [];
        $declaredViewRelatives = [];

        foreach ($rawVariants as $variantName => $variantCfg) {
            $variantName = (string) $variantName;
            $viewValue = $variantCfg['view'] ?? null;
            $canFallback = (bool) ($variantCfg['allowFallback'] ?? false);

            if (($viewValue === null || $viewValue === '') && $variantName === 'default') {
                throw new DomainException("missing_variant_view:{$key}:{$variantName}");
            }

            [$assetKeys, $jsKeys] = $this->assets->registerVariantAssetLists(
                $variantCfg,
                $key,
                $variantName,
                $assetVersion,
                $rootAlias,
                $realRoot,
                $blockSubPath,
                $inputs->allowedRoots,
                $baseCssEntries,
                $baseCssIds,
                $baseJsEntries,
                $baseJsIds,
                $declaredAssetRelatives,
            );
            $allowFallback[$variantName] = $canFallback;

            if ($viewValue === null || $viewValue === '') {
                $explicitSlots = $variantCfg['requiredSlots'] ?? $raw['requiredSlots'] ?? null;
                if (is_array($explicitSlots)) {
                    $slots = array_values(array_unique(array_filter(array_map(strval(...), $explicitSlots), static fn (string $s): bool => $s !== '')));
                    if ($slots === []) {
                        throw new DomainException("missing_view_contract:{$key}:{$variantName}");
                    }
                    $requiredSlotsByVariant[$variantName] = $slots;
                }

                continue;
            }

            $viewRel = PathGuard::assertSafeRelativePath((string) $viewValue);
            $pkgRelView = $blockSubPath.'/'.$viewRel;
            $resolvedView = PathGuard::resolveWithinRoot($realRoot, $pkgRelView, $inputs->allowedRoots);
            $sourceCode = (string) file_get_contents($resolvedView);
            TemplateGuard::assertSafeTemplate($sourceCode, $pkgRelView);
            $declaredViewRelatives[] = $viewRel;

            $requiredSlotsByVariant[$variantName] = $this->resolveVariantRequiredSlots(
                $raw,
                $variantCfg,
                $publicData,
                $sourceCode,
                $key,
                $variantName,
                $pkgRelView,
            );

            $variants[$variantName] = [
                'layer' => 'package',
                'owner' => $source->manifest->composerName,
                'rootAlias' => $rootAlias,
                'relativePath' => $pkgRelView,
                'path' => 'packages/'.basename($realRoot).'/'.$pkgRelView,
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
                $requiredSlotsByVariant[$variantName] ??= $requiredSlotsByVariant['default'];
            }
        }

        $this->mergeFallbackVariants($raw, $key, $allowFallback);

        $this->discovery->assertNoUnexpectedBlockFiles(
            $blockDir,
            $realRoot,
            $declaredViewRelatives,
            $declaredAssetRelatives,
        );

        $lang = $this->discovery->loadLangFiles($blockDir, $blockSubPath, $realRoot);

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
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private function normalizeSlots(array $raw, string $key): array
    {
        if (isset($raw['slots']) && is_array($raw['slots']) && $raw['slots'] !== []) {
            return array_values(array_map(strval(...), $raw['slots']));
        }
        if (isset($raw['slot']) && is_string($raw['slot']) && $raw['slot'] !== '') {
            return [$raw['slot']];
        }

        throw new DomainException("missing_slots:{$key}");
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private function validateChildSlots(array $raw, string $key): array
    {
        $childSlots = $raw['childSlots'] ?? [];
        if (! is_array($childSlots) || ! array_is_list($childSlots)) {
            throw new DomainException("invalid_child_slots:{$key}");
        }
        foreach ($childSlots as $childSlot) {
            if (! is_string($childSlot) || preg_match('/^[a-z][a-z0-9-]*$/', $childSlot) !== 1) {
                throw new DomainException("invalid_child_slots:{$key}");
            }
        }

        return $childSlots;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function validatePublicData(array $raw, BlockProfile $profile, string $key): array
    {
        $publicData = $raw['publicData'] ?? [];
        if (! is_array($publicData) || ! isset($publicData['required']) || ! is_array($publicData['required']) || $publicData['required'] === []) {
            throw new DomainException("invalid_public_data:{$key}");
        }
        $reader = $publicData['reader'] ?? null;
        if (is_string($reader) && $profile !== BlockProfile::Store) {
            if ($this->policy->isForbidden($reader)) {
                throw new DomainException("forbidden_store_dependency:{$reader}");
            }
        }

        /** @var array<string, mixed> $publicData */
        return $publicData;
    }

    /**
     * Derives versioned required slots from the provider Definition and verifies the package template satisfies them.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $variantCfg
     * @param  array<string, mixed>  $publicData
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
        $entityVars = self::contractVariablesFor($publicData);
        $explicit = $variantCfg['requiredSlots'] ?? $raw['requiredSlots'] ?? null;
        if (is_array($explicit)) {
            $slots = array_values(array_unique(array_filter(array_map(strval(...), $explicit), static fn (string $s): bool => $s !== '')));
            if ($slots === []) {
                throw new DomainException("missing_view_contract:{$blockKey}:{$variantName}");
            }
            $missingPkgSlots = TemplateGuard::missingRequiredSlots($templateSource, $slots, $entityVars);
            if ($missingPkgSlots !== []) {
                throw new DomainException('view_contract_mismatch:missing_required_slot:'.implode(',', $missingPkgSlots).':'.$pkgRelView);
            }

            return $slots;
        }

        $optionalData = array_flip(array_values(array_map(strval(...), $publicData['optional'] ?? [])));
        $slots = [];
        foreach (TemplateGuard::extractPropertiesForVariables($templateSource, $entityVars) as $prop) {
            if (! isset($optionalData[$prop])) {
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
     * @param  array<string, mixed>  $raw
     * @param  array<string, bool>  $allowFallback
     */
    private function mergeFallbackVariants(array $raw, string $key, array &$allowFallback): void
    {
        if (! isset($raw['fallbackVariants']) || ! is_array($raw['fallbackVariants'])) {
            return;
        }

        foreach ($raw['fallbackVariants'] as $fallbackKey => $fallbackFlag) {
            $name = is_int($fallbackKey) ? (string) $fallbackFlag : $fallbackKey;
            $enabled = is_int($fallbackKey) ? true : (bool) $fallbackFlag;
            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $name) !== 1) {
                throw new DomainException("invalid_fallback_variant:{$key}:{$name}");
            }
            $allowFallback[$name] ??= $enabled;
        }
    }
}
