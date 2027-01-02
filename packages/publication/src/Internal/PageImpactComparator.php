<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\Slot;
use Flex\Content\Editing\ResolveField;

/**
 * Compares candidate page revisions against the active baseline to compute
 * effectively changed pages, occurrence counts, shared section impacts, and
 * deterministic local/locked/detached field exceptions.
 */
final readonly class PageImpactComparator
{
    public function __construct(
        private ResolveField $resolveField = new ResolveField,
        private EffectiveValuesResolver $effectiveValues = new EffectiveValuesResolver,
    ) {}

    /**
     * @param  list<string>  $nodeIds
     * @param  array<string, array<string, Revision>>  $beforeRevs
     * @param  array<string, array<string, Revision>>  $afterRevs
     * @param  array<string, array<string, array{values: array<string, mixed>, ancestors: list<string>}>>  $beforeSections
     * @param  array<string, array<string, array{values: array<string, mixed>, ancestors: list<string>}>>  $afterSections
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     * @param  ?array<string, array<string, mixed>>  $beforeLockedValuesByInstance
     * @param  ?array<string, array<string, mixed>>  $beforeThemeDefaultsByBlock
     * @return array{
     *     affectedPages: list<array<string, mixed>>,
     *     exceptions: list<array<string, mixed>>,
     *     sectionImpacts: array<string, array{target: string, linkedPages: int, linkedOccurrences: int, changedPages: int, changedOccurrences: int, overriddenPages: int, pages: list<array<string, mixed>>}>
     * }
     */
    public function comparePages(
        array $nodeIds,
        array $beforeRevs,
        array $afterRevs,
        array $beforeSections,
        array $afterSections,
        array $lockedValuesByInstance,
        array $themeDefaultsByBlock,
        ?array $beforeLockedValuesByInstance = null,
        ?array $beforeThemeDefaultsByBlock = null,
    ): array {
        $affectedPages = [];
        $exceptions = [];
        /** @var array<string, array<string, mixed>> $sectionAccumulator */
        $sectionAccumulator = [];
        $beforeLockedMap = $beforeLockedValuesByInstance ?? $lockedValuesByInstance;
        $beforeThemeMap = $beforeThemeDefaultsByBlock ?? $themeDefaultsByBlock;

        foreach ($nodeIds as $nodeId) {
            $nodeId = (string) $nodeId;
            $locales = array_keys($afterRevs[$nodeId]);
            sort($locales, SORT_STRING);
            foreach ($locales as $locale) {
                $afterRev = $afterRevs[$nodeId][$locale];
                if (! $afterRev->body instanceof PageBody) {
                    continue;
                }
                $beforeRev = $beforeRevs[$nodeId][$locale] ?? null;
                $beforePage = ($beforeRev !== null && $beforeRev->body instanceof PageBody) ? $beforeRev->body : null;

                $pageResult = $this->comparePage(
                    nodeId: $nodeId,
                    locale: $locale,
                    beforeRev: $beforeRev,
                    beforePage: $beforePage,
                    afterRev: $afterRev,
                    afterPage: $afterRev->body,
                    beforeSections: $beforeSections[$locale] ?? [],
                    afterSections: $afterSections[$locale] ?? [],
                    lockedByInstance: $lockedValuesByInstance,
                    themeDefaults: $themeDefaultsByBlock,
                    beforeLockedByInstance: $beforeLockedMap,
                    beforeThemeDefaults: $beforeThemeMap,
                    sectionAccumulator: $sectionAccumulator,
                    exceptions: $exceptions,
                );

                if ($pageResult !== null) {
                    $affectedPages[] = $pageResult;
                }
            }
        }

        // Sort exceptions deterministically so impactHash is independent of UI disclosure order.
        usort($exceptions, static function (array $a, array $b): int {
            $cmp = strcmp((string) $a['nodeId'], (string) $b['nodeId']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string) $a['locale'], (string) $b['locale']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp(implode('/', $a['instanceChain']), implode('/', $b['instanceChain']));
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string) $a['field'], (string) $b['field']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) $a['reason'], (string) $b['reason']);
        });

        ksort($sectionAccumulator, SORT_STRING);
        $sectionImpacts = [];
        foreach ($sectionAccumulator as $sectionKey => $acc) {
            $pageList = array_values($acc['pages']);
            usort($pageList, static function (array $a, array $b): int {
                $aNode = is_string($a['nodeId'] ?? null) ? $a['nodeId'] : '';
                $bNode = is_string($b['nodeId'] ?? null) ? $b['nodeId'] : '';
                $cmp = strcmp($aNode, $bNode);
                if ($cmp !== 0) {
                    return $cmp;
                }
                $aLocale = is_string($a['locale'] ?? null) ? $a['locale'] : '';
                $bLocale = is_string($b['locale'] ?? null) ? $b['locale'] : '';

                return strcmp($aLocale, $bLocale);
            });

            $linkedPages = count($pageList);
            $changedPages = 0;
            $overriddenPages = 0;
            $linkedOccurrences = 0;
            $changedOccurrences = 0;

            foreach ($pageList as $p) {
                $linkedOccurrences += (int) $p['occurrences'];
                $changedOccurrences += (int) $p['changedOccurrences'];
                if ((int) $p['changedOccurrences'] > 0) {
                    $changedPages++;
                } else {
                    $overriddenPages++;
                }
            }

            $sectionImpacts[$sectionKey] = [
                'target' => $sectionKey,
                'linkedPages' => $linkedPages,
                'linkedOccurrences' => $linkedOccurrences,
                'changedPages' => $changedPages,
                'changedOccurrences' => $changedOccurrences,
                'overriddenPages' => $overriddenPages,
                'pages' => $pageList,
            ];
        }

        return [
            'affectedPages' => $affectedPages,
            'exceptions' => $exceptions,
            'sectionImpacts' => $sectionImpacts,
        ];
    }

    /**
     * @param  array<string, array{values: array<string, mixed>, ancestors: list<string>}>  $beforeSections
     * @param  array<string, array{values: array<string, mixed>, ancestors: list<string>}>  $afterSections
     * @param  array<string, array<string, mixed>>  $lockedByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaults
     * @param  array<string, array<string, mixed>>  $beforeLockedByInstance
     * @param  array<string, array<string, mixed>>  $beforeThemeDefaults
     * @param  array<string, array<string, mixed>>  $sectionAccumulator
     * @param  list<array<string, mixed>>  $exceptions
     * @return ?array<string, mixed>
     */
    private function comparePage(
        string $nodeId,
        string $locale,
        ?Revision $beforeRev,
        ?PageBody $beforePage,
        Revision $afterRev,
        PageBody $afterPage,
        array $beforeSections,
        array $afterSections,
        array $lockedByInstance,
        array $themeDefaults,
        array $beforeLockedByInstance,
        array $beforeThemeDefaults,
        array &$sectionAccumulator,
        array &$exceptions,
    ): ?array {
        $beforePlacements = $beforePage instanceof PageBody ? $this->flattenPlacements($beforePage->slots) : [];
        $afterPlacements = $this->flattenPlacements($afterPage->slots);

        $beforeByChain = [];
        foreach ($beforePlacements as $item) {
            $beforeByChain[implode('/', $item['chain'])] = $item['placement'];
        }

        $effectiveChanges = [];
        $pageOccurrences = 0;
        $pageChangedOccurrences = 0;

        $revisionChanged = ! $beforeRev instanceof Revision || $beforeRev->key->revision !== $afterRev->key->revision;
        if ($beforePage instanceof PageBody && ($beforePage->slug !== $afterPage->slug || $beforePage->seo !== $afterPage->seo || $beforePage->parentId !== $afterPage->parentId)) {
            $effectiveChanges[] = [
                'scope' => 'page_meta',
                'beforeSlug' => $beforePage->slug,
                'afterSlug' => $afterPage->slug,
                'beforeSeo' => $beforePage->seo,
                'afterSeo' => $afterPage->seo,
            ];
        } elseif (! $beforePage instanceof PageBody) {
            $effectiveChanges[] = [
                'scope' => 'page_added',
                'afterSlug' => $afterPage->slug,
                'revision' => $afterRev->key->revision,
            ];
        }

        foreach ($afterPlacements as $item) {
            /** @var Placement $afterP */
            $afterP = $item['placement'];
            /** @var list<string> $chain */
            $chain = $item['chain'];
            $chainKey = implode('/', $chain);
            /** @var ?Placement $beforeP */
            $beforeP = $beforeByChain[$chainKey] ?? null;

            $afterSecEntry = $afterP->preset !== null ? ($afterSections[$afterP->preset] ?? null) : null;
            $beforeSecEntry = ($beforeP !== null && $beforeP->preset !== null) ? ($beforeSections[$beforeP->preset] ?? null) : null;
            $afterShared = $afterSecEntry !== null ? $afterSecEntry['values'] : [];
            $beforeShared = $beforeSecEntry !== null ? $beforeSecEntry['values'] : [];
            $afterAncestors = $afterSecEntry !== null ? $afterSecEntry['ancestors'] : ($afterP->preset !== null ? [$afterP->preset] : []);

            $locked = $lockedByInstance[$afterP->instance] ?? [];
            $theme = $themeDefaults[$afterP->type] ?? [];
            $beforeLocked = $beforeP !== null ? ($beforeLockedByInstance[$beforeP->instance] ?? []) : [];
            $beforeTheme = $beforeP !== null ? ($beforeThemeDefaults[$beforeP->type] ?? []) : [];
            $schema = $this->effectiveValues->schemaDefaults($afterP->type);

            $fieldNames = array_values(array_unique(array_merge(
                array_keys($afterP->overrides),
                $beforeP !== null ? array_keys($beforeP->overrides) : [],
                array_keys($afterShared),
                array_keys($beforeShared),
                array_keys($locked),
                array_keys($beforeLocked),
                array_keys($theme),
                array_keys($beforeTheme),
                array_keys($schema),
            )));
            sort($fieldNames, SORT_STRING);

            $placementChangedFields = [];

            foreach ($fieldNames as $field) {
                $afterRes = $this->effectiveValues->resolveField(
                    resolveField: $this->resolveField,
                    blockType: $afterP->type,
                    field: $field,
                    localOverrides: $afterP->overrides,
                    sharedValues: $afterShared,
                    lockedValues: $locked,
                    themeDefaults: $theme,
                );

                $beforeRes = $beforeP !== null ? $this->effectiveValues->resolveField(
                    resolveField: $this->resolveField,
                    blockType: $beforeP->type,
                    field: $field,
                    localOverrides: $beforeP->overrides,
                    sharedValues: $beforeShared,
                    lockedValues: $beforeLocked,
                    themeDefaults: $beforeTheme,
                ) : ['present' => false];

                $afterVal = $afterRes['present'] ? $afterRes['value'] : null;
                $beforeVal = $beforeRes['present'] ? $beforeRes['value'] : null;
                $afterSource = $afterRes['present'] ? $afterRes['source'] : null;

                if ($beforeP === null || $beforeRes['present'] !== $afterRes['present'] || $beforeVal !== $afterVal) {
                    $placementChangedFields[$field] = [
                        'before' => $beforeVal,
                        'after' => $afterVal,
                        'source' => $afterSource,
                    ];
                }

                // Record exceptions for local override, developer lock, or detached copy provenance!
                if ($afterP->preset !== null && array_key_exists($field, $afterShared)) {
                    if ($afterSource === 'locked') {
                        $exceptions[] = [
                            'nodeId' => $nodeId,
                            'locale' => $locale,
                            'instanceChain' => $chain,
                            'field' => $field,
                            'reason' => 'locked',
                            'preset' => $afterP->preset,
                            'effectiveValue' => $afterVal,
                            'sharedValue' => $afterShared[$field],
                            'origin' => $afterP->origin,
                        ];
                    } elseif ($afterSource === 'local') {
                        $exceptions[] = [
                            'nodeId' => $nodeId,
                            'locale' => $locale,
                            'instanceChain' => $chain,
                            'field' => $field,
                            'reason' => 'local',
                            'preset' => $afterP->preset,
                            'effectiveValue' => $afterVal,
                            'sharedValue' => $afterShared[$field],
                            'origin' => $afterP->origin,
                        ];
                    }
                } elseif ($afterP->preset === null && $afterP->origin !== null && ($afterP->origin['detachedFrom'] ?? null) !== null) {
                    $exceptions[] = [
                        'nodeId' => $nodeId,
                        'locale' => $locale,
                        'instanceChain' => $chain,
                        'field' => $field,
                        'reason' => 'detached',
                        'preset' => (string) $afterP->origin['detachedFrom'],
                        'effectiveValue' => $afterVal,
                        'origin' => $afterP->origin,
                    ];
                }
            }

            if ($beforeP !== null && $beforeP->variant !== $afterP->variant) {
                $placementChangedFields['__variant'] = [
                    'before' => $beforeP->variant,
                    'after' => $afterP->variant,
                    'source' => 'local',
                ];
            }

            if ($placementChangedFields !== []) {
                $pageChangedOccurrences++;
                $effectiveChanges[] = [
                    'scope' => 'placement',
                    'instanceChain' => $chain,
                    'type' => $afterP->type,
                    'preset' => $afterP->preset,
                    'fields' => $placementChangedFields,
                ];
            }

            // Track shared section impact across the FULL section inheritance chain (T11-R1-09)
            // per unique page (nodeId + locale) AND per occurrence!
            if ($afterAncestors !== []) {
                $pageOccurrences++;
                $pageKey = "{$nodeId}:{$locale}";
                $occChanged = $placementChangedFields !== [];
                foreach ($afterAncestors as $secKey) {
                    $sectionAccumulator[$secKey] ??= ['pages' => []];
                    if (! isset($sectionAccumulator[$secKey]['pages'][$pageKey])) {
                        $sectionAccumulator[$secKey]['pages'][$pageKey] = [
                            'nodeId' => $nodeId,
                            'locale' => $locale,
                            'slug' => '/'.ltrim($afterPage->slug, '/'),
                            'occurrences' => 0,
                            'changedOccurrences' => 0,
                            'details' => [],
                        ];
                    }
                    $sectionAccumulator[$secKey]['pages'][$pageKey]['occurrences']++;
                    if ($occChanged) {
                        $sectionAccumulator[$secKey]['pages'][$pageKey]['changedOccurrences']++;
                    }
                    $sectionAccumulator[$secKey]['pages'][$pageKey]['details'][] = [
                        'instanceChain' => $chain,
                        'changed' => $occChanged,
                        'changedFields' => $placementChangedFields,
                    ];
                }
            }
        }

        // Check if any placement was removed compared to before.
        foreach ($beforeByChain as $chainKey => $beforeP) {
            $stillExists = array_any($afterPlacements, fn (array $item): bool => implode('/', $item['chain']) === $chainKey);
            if (! $stillExists) {
                $effectiveChanges[] = [
                    'scope' => 'placement_removed',
                    'instanceChain' => explode('/', $chainKey),
                    'type' => $beforeP->type,
                ];
            }
        }

        if ($effectiveChanges === [] && ! $revisionChanged) {
            return null;
        }

        return [
            'nodeId' => $nodeId,
            'locale' => $locale,
            'slug' => '/'.ltrim($afterPage->slug, '/'),
            'beforeRevision' => $beforeRev?->key->revision,
            'afterRevision' => $afterRev->key->revision,
            'occurrences' => $pageOccurrences,
            'changedOccurrences' => $pageChangedOccurrences,
            'changed' => $effectiveChanges !== [],
            'effectiveChanges' => $effectiveChanges,
        ];
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  list<string>  $parentChain
     * @return list<array{chain: list<string>, placement: Placement}>
     */
    private function flattenPlacements(array $slots, array $parentChain = []): array
    {
        $out = [];
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $chain = [...$parentChain, $placement->instance];
                $out[] = ['chain' => $chain, 'placement' => $placement];
                if ($placement->slots !== []) {
                    array_push($out, ...$this->flattenPlacements($placement->slots, $chain));
                }
            }
        }

        return $out;
    }
}
