<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Slot;

/**
 * Computes scope confirmation summary and 4/6 -> 4/8 -> 8/8 snapshots for T11 handoff.
 * Recursively walks nested placements and tracks every individual placement address (including
 * multiple placements per page), local/locked exceptions, and detached copies without mutating
 * any published generation.
 */
final class ImpactPreview
{
    public function __construct(
        private readonly ResolveField $resolveField = new ResolveField(),
    ) {}

    /**
     * @param list<DraftDocument> $pages
     * @param array<string, mixed> $beforeSectionValues
     * @param array<string, mixed> $afterSectionValues
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, mixed> $themeDefaults
     * @param array<string, mixed> $schemaDefaults
     * @return array{
     *     section: string,
     *     field: string,
     *     connectedPages: list<string>,
     *     changedPages: list<string>,
     *     exceptions: list<array{nodeId: string, slug: string, instance: string, instanceChain: list<string>, slot: string, reason: string, effectiveValue: mixed, valueAfterReset: mixed}>,
     *     detachedCopies: list<array{nodeId: string, slug: string, instance: string, instanceChain: list<string>, slot: string, detachedFrom: string, effectiveValue: mixed}>,
     *     effectiveByPage: array<string, mixed>,
     *     effectiveByPlacement: array<string, mixed>,
     *     affectedPlacements: list<array{nodeId: string, slug: string, instance: string, instanceChain: list<string>, slot: string, before: mixed, after: mixed, source: string, changed: bool}>,
     *     summary: string
     * }
     */
    public function compareSharedSection(
        string $sectionId,
        string $field,
        array $pages,
        array $beforeSectionValues,
        array $afterSectionValues,
        callable $accepts,
        array $lockedValuesByInstance = [],
        array $themeDefaults = [],
        array $schemaDefaults = [],
    ): array {
        $connected = [];
        $changed = [];
        $exceptions = [];
        $detachedCopies = [];
        $effectiveByPage = [];
        $effectiveByPlacement = [];
        $affectedPlacements = [];

        foreach ($pages as $page) {
            if (!$page->body instanceof PageBody) {
                continue;
            }
            $this->walkSlots(
                nodeId: $page->key->nodeId,
                slug: '/'.$page->body->slug,
                slots: $page->body->slots,
                parentChain: [],
                sectionId: $sectionId,
                field: $field,
                beforeSectionValues: $beforeSectionValues,
                afterSectionValues: $afterSectionValues,
                accepts: $accepts,
                lockedValuesByInstance: $lockedValuesByInstance,
                themeDefaults: $themeDefaults,
                schemaDefaults: $schemaDefaults,
                connected: $connected,
                changed: $changed,
                exceptions: $exceptions,
                detachedCopies: $detachedCopies,
                effectiveByPage: $effectiveByPage,
                effectiveByPlacement: $effectiveByPlacement,
                affectedPlacements: $affectedPlacements,
            );
        }

        sort($connected, SORT_STRING);
        sort($changed, SORT_STRING);

        $summaryParts = ['Связано '.count($connected).' страницы (размещений: '.count($affectedPlacements).').'];
        if ($changed !== []) {
            $summaryParts[] = 'Изменится '.count($changed).', '.implode(', ', $changed).'.';
        }
        foreach ($exceptions as $ex) {
            $summaryParts[] = "На {$ex['slug']} ({$ex['instance']}) оставлено {$ex['effectiveValue']} ({$ex['reason']}).";
        }

        return [
            'section' => $sectionId,
            'field' => $field,
            'connectedPages' => $connected,
            'changedPages' => $changed,
            'exceptions' => $exceptions,
            'detachedCopies' => $detachedCopies,
            'effectiveByPage' => $effectiveByPage,
            'effectiveByPlacement' => $effectiveByPlacement,
            'affectedPlacements' => $affectedPlacements,
            'summary' => implode(' ', $summaryParts),
        ];
    }

    /**
     * @param array<string, Slot> $slots
     * @param list<string> $parentChain
     * @param array<string, mixed> $beforeSectionValues
     * @param array<string, mixed> $afterSectionValues
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, mixed> $themeDefaults
     * @param array<string, mixed> $schemaDefaults
     * @param list<string> $connected
     * @param list<string> $changed
     * @param list<array<string, mixed>> $exceptions
     * @param list<array<string, mixed>> $detachedCopies
     * @param array<string, mixed> $effectiveByPage
     * @param array<string, mixed> $effectiveByPlacement
     * @param list<array<string, mixed>> $affectedPlacements
     */
    private function walkSlots(
        string $nodeId,
        string $slug,
        array $slots,
        array $parentChain,
        string $sectionId,
        string $field,
        array $beforeSectionValues,
        array $afterSectionValues,
        callable $accepts,
        array $lockedValuesByInstance,
        array $themeDefaults,
        array $schemaDefaults,
        array &$connected,
        array &$changed,
        array &$exceptions,
        array &$detachedCopies,
        array &$effectiveByPage,
        array &$effectiveByPlacement,
        array &$affectedPlacements,
    ): void {
        foreach ($slots as $slotName => $slot) {
            foreach ($slot->placements as $placement) {
                $chain = [...$parentChain, $placement->instance];
                $placementKey = "{$nodeId}:{$placement->instance}";

                if ($placement->preset === null && ($placement->origin['detachedFrom'] ?? null) === $sectionId) {
                    $res = $this->resolveField->handle($field, [
                        'locked' => $lockedValuesByInstance[$placement->instance] ?? [],
                        'local' => $placement->overrides,
                        'shared' => [],
                        'call' => [],
                        'theme' => $themeDefaults,
                        'schema' => $schemaDefaults,
                    ], $accepts);
                    $detachedCopies[] = [
                        'nodeId' => $nodeId,
                        'slug' => $slug,
                        'instance' => $placement->instance,
                        'instanceChain' => $chain,
                        'slot' => $slotName,
                        'detachedFrom' => $sectionId,
                        'effectiveValue' => $res['present'] ? $res['value'] : null,
                    ];
                } elseif ($placement->preset === $sectionId) {
                    if (!in_array($slug, $connected, true)) {
                        $connected[] = $slug;
                    }

                    $before = $this->resolveField->handle($field, [
                        'locked' => $lockedValuesByInstance[$placement->instance] ?? [],
                        'local' => $placement->overrides,
                        'shared' => $beforeSectionValues,
                        'call' => [],
                        'theme' => $themeDefaults,
                        'schema' => $schemaDefaults,
                    ], $accepts);

                    $after = $this->resolveField->handle($field, [
                        'locked' => $lockedValuesByInstance[$placement->instance] ?? [],
                        'local' => $placement->overrides,
                        'shared' => $afterSectionValues,
                        'call' => [],
                        'theme' => $themeDefaults,
                        'schema' => $schemaDefaults,
                    ], $accepts);

                    $beforeVal = $before['present'] ? $before['value'] : null;
                    $afterVal = $after['present'] ? $after['value'] : null;
                    $didChange = $beforeVal !== $afterVal;

                    $effectiveByPlacement[$placementKey] = $afterVal;
                    if (!array_key_exists($nodeId, $effectiveByPage)) {
                        $effectiveByPage[$nodeId] = $afterVal;
                    } elseif (is_array($effectiveByPage[$nodeId])) {
                        $effectiveByPage[$nodeId][$placement->instance] = $afterVal;
                    } else {
                        // Multiple linked placements on same page: preserve previous placement and add this one!
                        $prevPlacement = null;
                        foreach ($affectedPlacements as $prev) {
                            if ($prev['nodeId'] === $nodeId) {
                                $prevPlacement = $prev['instance'];
                                break;
                            }
                        }
                        $effectiveByPage[$nodeId] = [
                            (string) ($prevPlacement ?? 'first') => $effectiveByPage[$nodeId],
                            $placement->instance => $afterVal,
                        ];
                    }

                    $affectedPlacements[] = [
                        'nodeId' => $nodeId,
                        'slug' => $slug,
                        'instance' => $placement->instance,
                        'instanceChain' => $chain,
                        'slot' => $slotName,
                        'before' => $beforeVal,
                        'after' => $afterVal,
                        'source' => (string) ($after['source'] ?? 'none'),
                        'changed' => $didChange,
                    ];

                    if ($didChange) {
                        if (!in_array($slug, $changed, true)) {
                            $changed[] = $slug;
                        }
                    } elseif ($after['present'] && ($after['source'] === 'local' || $after['source'] === 'locked')) {
                        $exceptions[] = [
                            'nodeId' => $nodeId,
                            'slug' => $slug,
                            'instance' => $placement->instance,
                            'instanceChain' => $chain,
                            'slot' => $slotName,
                            'reason' => $after['source'],
                            'effectiveValue' => $afterVal,
                            'valueAfterReset' => $afterSectionValues[$field] ?? null,
                        ];
                    }
                }

                // Always recurse into nested child slots regardless of parent placement's preset!
                if ($placement->slots !== []) {
                    $this->walkSlots(
                        nodeId: $nodeId,
                        slug: $slug,
                        slots: $placement->slots,
                        parentChain: $chain,
                        sectionId: $sectionId,
                        field: $field,
                        beforeSectionValues: $beforeSectionValues,
                        afterSectionValues: $afterSectionValues,
                        accepts: $accepts,
                        lockedValuesByInstance: $lockedValuesByInstance,
                        themeDefaults: $themeDefaults,
                        schemaDefaults: $schemaDefaults,
                        connected: $connected,
                        changed: $changed,
                        exceptions: $exceptions,
                        detachedCopies: $detachedCopies,
                        effectiveByPage: $effectiveByPage,
                        effectiveByPlacement: $effectiveByPlacement,
                        affectedPlacements: $affectedPlacements,
                    );
                }
            }
        }
    }
}
