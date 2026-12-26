<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Themes\BuildLayers;

/**
 * Single effective-value resolver shared by PreparePublication, CompareImpact, Publish, and ReadPublishedPage
 * (T11-R1-09): resolves theme inheritance defaults, full acyclic shared-section preset chains,
 * and field precedence (locked > local > shared > theme > schema) identically everywhere.
 */
final class EffectiveValuesResolver
{
    /** @var array<string, array<string, mixed>> */
    public const array SCHEMA_DEFAULTS = [];

    /** @return array<string, mixed> */
    public static function schemaDefaultsFor(string $blockType): array
    {
        $defaults = self::SCHEMA_DEFAULTS[$blockType] ?? [];
        if (function_exists('app') && app()->bound(BlockSnapshotRegistry::class)) {
            $provider = app(BlockSnapshotRegistry::class)->forBlock($blockType);
            if ($provider !== null) {
                $defaults = array_replace($defaults, $provider->schemaDefaults($blockType));
            }
        }

        return $defaults;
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
            if (! is_array($fields)) {
                continue;
            }
            foreach ($fields as $field => $value) {
                $resolved[(string) $blockType][(string) $field] = $value;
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
     * @return array<string, array<string, array{values: array<string, mixed>, ancestors: list<string>}>>
     */
    public static function resolveSectionsFromRevisions(array $revs): array
    {
        /** @var array<string, array<string, array<string, mixed>>> $rawByLocale */
        $rawByLocale = [];
        foreach ($revs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if ($rev->body instanceof SectionBody) {
                    $rawByLocale[(string) $locale][(string) $nodeId] = $rev->body->values;
                }
            }
        }

        $out = [];
        foreach ($rawByLocale as $locale => $sections) {
            $out[$locale] = self::resolveSectionsForLocale($sections);
        }

        return $out;
    }

    /**
     * Resolves full acyclic section preset inheritance chains for a single locale map (sectionId => raw values).
     *
     * @param  array<string, array<string, mixed>>  $rawSections
     * @return array<string, array{values: array<string, mixed>, ancestors: list<string>}>
     */
    public static function resolveSectionsForLocale(array $rawSections): array
    {
        $resolved = [];
        foreach ($rawSections as $sectionId => $values) {
            $chainValues = [];
            $ancestors = [];
            $visited = [];
            $cursor = (string) $sectionId;

            while ($cursor !== '' && isset($rawSections[$cursor]) && ! isset($visited[$cursor])) {
                $visited[$cursor] = true;
                $ancestors[] = $cursor;
                $chainValues[] = $rawSections[$cursor];
                $next = $rawSections[$cursor]['preset'] ?? null;
                $cursor = is_string($next) ? $next : '';
            }

            $merged = [];
            foreach (array_reverse($chainValues) as $layer) {
                foreach ($layer as $k => $v) {
                    if ($k !== 'preset') {
                        $merged[(string) $k] = $v;
                    }
                }
            }
            ksort($merged, SORT_STRING);

            $resolved[(string) $sectionId] = [
                'values' => $merged,
                'ancestors' => $ancestors,
            ];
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
     * @return array{present: true, value: mixed, source: string, locked: bool}|array{present: false}
     */
    public static function resolveFieldValue(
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
        $schema = array_replace(self::schemaDefaultsFor($blockType), $schemaDefaults);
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
            if (! is_array($fields)) {
                continue;
            }
            ksort($fields, SORT_STRING);
            $out[(string) $k] = $fields;
        }

        return $out;
    }
}
