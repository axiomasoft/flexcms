<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Documents\Placement;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Editing\ResolveField;
use Flex\Publication\BlockSnapshotRegistry;
use Flex\Publication\Contracts\BlockSnapshotProvider;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Themes\BuildLayers;

/**
 * Single effective-value resolver shared by PrepareRelease, CompareImpact, PublishRelease, and ReadPublishedPage
 * (T11-R1-09): resolves theme inheritance defaults, full acyclic shared-section preset chains,
 * and field precedence (locked > local > shared > theme > schema) identically everywhere.
 */
final class EffectiveValuesResolver
{
    /**
     * Resolves all fields declared by a registered block through the canonical layer ladder.
     * Missing fields remain absent so required-field failures are not hidden by a fallback value.
     *
     * @param  array<string, mixed>  $shared
     * @param  array<string, mixed>  $locked
     * @param  array<string, mixed>  $theme
     * @return array<string, mixed>|null
     */
    public function resolveRegisteredBlockData(
        ResolveField $resolveField,
        Placement $placement,
        BlockRegistry $registry,
        array $shared,
        array $locked,
        array $theme,
    ): ?array {
        $spec = $registry->blocks[$placement->type] ?? null;
        if ($spec === null) {
            return null;
        }

        $schemaDefaults = [];
        foreach ($spec->fields as $field => $definition) {
            if (array_key_exists('default', $definition)) {
                $schemaDefaults[$field] = $definition['default'];
            }
        }

        $resolved = [];
        foreach (array_keys($spec->fields) as $field) {
            $result = $this->resolveField(
                resolveField: $resolveField,
                blockType: $placement->type,
                field: $field,
                localOverrides: $placement->overrides,
                sharedValues: $shared,
                lockedValues: $locked,
                themeDefaults: $theme,
                schemaDefaults: $schemaDefaults,
            );
            if ($result['present']) {
                $resolved[$field] = $result['value'];
            }
        }

        return $resolved;
    }

    /** @var array<string, array<string, mixed>> */
    private array $schemaDefaultsCache = [];

    public function __construct(
        private readonly ?BlockSnapshotRegistry $snapshots = null,
    ) {}

    /** @return array<string, mixed> */
    public function schemaDefaults(string $blockType): array
    {
        if (array_key_exists($blockType, $this->schemaDefaultsCache)) {
            return $this->schemaDefaultsCache[$blockType];
        }

        $provider = $this->snapshots?->forBlock($blockType);

        return $this->schemaDefaultsCache[$blockType] = $provider instanceof BlockSnapshotProvider
            ? $provider->schemaDefaults($blockType)
            : [];
    }

    /**
     * Resolves merged theme defaults (parent theme -> child theme -> explicit overrides) per block type.
     *
     * @param  array<string, array<string, mixed>>  $explicitOverrides
     * @return array<string, array<string, mixed>>
     */
    public static function resolveThemeDefaults(
        BlockRegistry $registry,
        string $themeKey,
        array $explicitOverrides = [],
    ): array {
        $resolved = [];
        if (isset($registry->themes[$themeKey])) {
            $parentKey = BuildLayers::resolveSingleParent($themeKey, $registry->themes);
            $chain = [];
            if ($parentKey !== null && isset($registry->themes[$parentKey])) {
                $chain[] = $registry->themes[$parentKey]['defaults'] ?? [];
            }
            $chain[] = $registry->themes[$themeKey]['defaults'] ?? [];

            foreach ($chain as $defaultsByBlock) {
                if (! is_array($defaultsByBlock)) {
                    continue;
                }
                foreach ($defaultsByBlock as $blockType => $fields) {
                    if (! is_array($fields)) {
                        continue;
                    }
                    foreach ($fields as $field => $value) {
                        $resolved[(string) $blockType][(string) $field] = $value;
                    }
                }
            }
        }

        foreach ($explicitOverrides as $blockType => $fields) {
            foreach ($fields as $field => $value) {
                $resolved[$blockType][$field] = $value;
            }
        }

        ksort($resolved, SORT_STRING);
        foreach ($resolved as $blockType => $fields) {
            ksort($fields, SORT_STRING);
            $resolved[$blockType] = $fields;
        }

        return $resolved;
    }

    /**
     * Resolves full acyclic section preset inheritance chains from Revision map (nodeId => locale => Revision).
     *
     * @param  array<string, array<string, Revision>>  $revs
     * @param  array<string, string>  $aliases  Handle or lowercased UUID => manifest key in $revs.
     * @return array<string, array<string, array{values: array<string, mixed>, ancestors: list<string>}>>
     */
    public static function resolveSectionsFromRevisions(array $revs, array $aliases = []): array
    {
        /** @var array<string, array<string, array<string, mixed>>> $rawByLocale */
        $rawByLocale = [];
        foreach ($revs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if ($rev->body instanceof SectionBody) {
                    $rawByLocale[$locale][strval($nodeId)] = $rev->body->values;
                }
            }
        }

        $out = [];
        foreach ($rawByLocale as $locale => $sections) {
            $out[$locale] = self::resolveSectionsForLocale($sections, $aliases);
        }

        return $out;
    }

    /**
     * Resolves full acyclic section preset inheritance chains for a single locale map (sectionId => raw values).
     *
     * @param  array<string, array<string, mixed>>  $rawSections
     * @param  array<string, string>  $aliases  Handle or lowercased UUID => canonical key in $rawSections.
     * @return array<string, array{values: array<string, mixed>, ancestors: list<string>}>
     */
    public static function resolveSectionsForLocale(array $rawSections, array $aliases = []): array
    {
        $resolve = static fn (string $id): string => $aliases[$id] ?? $aliases[strtolower($id)] ?? $id;
        $resolved = [];
        foreach ($rawSections as $sectionId => $values) {
            $chainValues = [];
            $ancestors = [];
            $visited = [];
            $cursor = strval($sectionId);

            while ($cursor !== '' && isset($rawSections[$cursor]) && ! isset($visited[$cursor])) {
                $visited[$cursor] = true;
                $ancestors[] = $cursor;
                $chainValues[] = $rawSections[$cursor];
                $next = $rawSections[$cursor]['preset'] ?? null;
                $cursor = is_string($next) ? $resolve($next) : '';
            }

            $merged = [];
            foreach (array_reverse($chainValues) as $layer) {
                foreach ($layer as $k => $v) {
                    if ($k !== 'preset') {
                        $merged[$k] = $v;
                    }
                }
            }
            ksort($merged, SORT_STRING);

            $resolved[strval($sectionId)] = [
                'values' => $merged,
                'ancestors' => $ancestors,
            ];
        }

        // Duplicate entries under any alias pointing to a resolved section key so UUID/handle refs both resolve.
        foreach ($aliases as $alias => $target) {
            if (! isset($resolved[$alias]) && isset($resolved[$target])) {
                $resolved[$alias] = $resolved[$target];
            }
        }

        ksort($resolved, SORT_STRING);

        return $resolved;
    }

    /**
     * Resolves one placement field using the exact canonical C4 layer order.
     *
     * @param  array<string, mixed>  $localOverrides
     * @param  array<string, mixed>  $sharedValues
     * @param  array<string, mixed>  $lockedValues
     * @param  array<string, mixed>  $themeDefaults
     * @param  (callable(mixed): bool)|null  $accepts
     * @param  array<string, mixed>  $schemaDefaults
     * @return array{present: true, value: mixed, source: string, locked: bool}|array{present: false}
     */
    public function resolveField(
        ResolveField $resolveField,
        string $blockType,
        string $field,
        array $localOverrides,
        array $sharedValues,
        array $lockedValues,
        array $themeDefaults,
        ?callable $accepts = null,
        array $schemaDefaults = [],
    ): array {
        $schema = array_replace($this->schemaDefaults($blockType), $schemaDefaults);
        $validator = $accepts ?? static fn (mixed $v): bool => true;

        return $resolveField->handle(
            $field,
            [
                'locked' => $lockedValues,
                'local' => $localOverrides,
                'shared' => $sharedValues,
                'theme' => $themeDefaults,
                'schema' => $schema,
            ],
            $validator,
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @return array<string, array<string, mixed>>
     */
    public static function normalizeNestedMap(array $lockedValuesByInstance): array
    {
        $out = [];
        $keys = array_keys($lockedValuesByInstance);
        sort($keys, SORT_STRING);
        foreach ($keys as $k) {
            $fields = $lockedValuesByInstance[$k];
            ksort($fields, SORT_STRING);
            $out[$k] = $fields;
        }

        return $out;
    }
}
