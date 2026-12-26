<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Render\Data\BlockRegistry;

/**
 * Computes scope confirmation summary and 4/6 -> 4/8 -> 8/8 snapshots for T11 handoff.
 * Recursively walks nested placements and tracks every individual placement address (including
 * multiple placements per page), local/locked exceptions, and detached copies without mutating
 * any published generation.
 */
final class ImpactPreview
{
    public function __construct(
        private readonly ResolveField $resolveField = new ResolveField,
    ) {}

    /**
     * @param  list<DraftDocument>  $pages
     * @param  array<string, mixed>  $beforeSectionValues
     * @param  array<string, mixed>  $afterSectionValues
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, mixed>  $themeDefaults
     * @param  array<string, mixed>  $schemaDefaults
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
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
        ?callable $accepts = null,
        array $lockedValuesByInstance = [],
        array $themeDefaults = [],
        array $schemaDefaults = [],
        ?BlockRegistry $registry = null,
        array $themeDefaultsByBlock = [],
    ): array {
        if ($registry === null && $accepts === null) {
            throw new \InvalidArgumentException('A block registry or field validator is required.');
        }
        $resolve = function (Placement $placement, array $shared) use (
            $field, $registry, $themeDefaultsByBlock, $lockedValuesByInstance, $accepts, $themeDefaults, $schemaDefaults,
        ): array {
            $layers = [
                'locked' => $lockedValuesByInstance[$placement->instance] ?? [],
                'local' => $placement->overrides,
                'shared' => $shared,
                'theme' => $themeDefaults,
                'schema' => $schemaDefaults,
            ];
            if ($registry !== null) {
                $spec = $registry->require($placement->type)->fields[$field] ?? null;
                if ($spec === null) {
                    // A connected block can consume a different subset of the section's fields.
                    return ['present' => false];
                }
                $layers['theme'] = $themeDefaultsByBlock[$placement->type] ?? [];
                $layers['schema'] = array_key_exists('default', $spec) ? [$field => $spec['default']] : [];
                $layers = array_intersect_key($layers, array_fill_keys($spec['allowedLayers'] ?? ResolveField::LAYER_ORDER, true));
                $accepts = static fn (mixed $value): bool => FieldSchemaValidator::accepts($spec, $value);
            }
            $effective = $this->resolveField->handle($field, $layers, $accepts);
            if (in_array($effective['source'] ?? null, ['local', 'locked'], true)) {
                $origin = $this->resolveField->explain($field, $layers, $accepts);
                $effective['valueAfterReset'] = $origin->afterReset['value'] ?? null;
            }

            return $effective;
        };

        $connected = [];
        $changed = [];
        $exceptions = [];
        $detachedCopies = [];
        $effectiveByPlacement = [];
        $affectedPlacements = [];

        foreach ($pages as $page) {
            if (! $page->body instanceof PageBody) {
                continue;
            }
            $this->walkSlots(
                nodeId: $page->key->nodeId,
                slug: '/'.$page->body->slug,
                slots: $page->body->slots,
                parentChain: [],
                sectionId: $sectionId,
                beforeSectionValues: $beforeSectionValues,
                afterSectionValues: $afterSectionValues,
                resolve: $resolve,
                connected: $connected,
                changed: $changed,
                exceptions: $exceptions,
                detachedCopies: $detachedCopies,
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
            $value = $ex['effectiveValue'];
            if (is_array($value)) {
                $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $summaryParts[] = "На {$ex['slug']} ({$ex['instance']}) оставлено {$value} ({$ex['reason']}).";
        }

        return [
            'section' => $sectionId,
            'field' => $field,
            'connectedPages' => $connected,
            'changedPages' => $changed,
            'exceptions' => $exceptions,
            'detachedCopies' => $detachedCopies,
            'effectiveByPage' => self::effectiveByPage($affectedPlacements),
            'effectiveByPlacement' => $effectiveByPlacement,
            'affectedPlacements' => $affectedPlacements,
            'summary' => implode(' ', $summaryParts),
        ];
    }

    /** Group by instance before unwrapping a single value, which may itself be an array. */
    public static function effectiveByPage(array $placements): array
    {
        $pages = [];
        foreach ($placements as $placement) {
            $pages[$placement['nodeId']][$placement['instance']] = $placement['after'];
        }

        return array_map(static fn (array $values) => count($values) === 1 ? reset($values) : $values, $pages);
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  list<string>  $parentChain
     * @param  array<string, mixed>  $beforeSectionValues
     * @param  array<string, mixed>  $afterSectionValues
     * @param  callable(Placement, array): array  $resolve
     * @param  list<string>  $connected
     * @param  list<string>  $changed
     * @param  list<array<string, mixed>>  $exceptions
     * @param  list<array<string, mixed>>  $detachedCopies
     * @param  array<string, mixed>  $effectiveByPlacement
     * @param  list<array<string, mixed>>  $affectedPlacements
     */
    private function walkSlots(
        string $nodeId,
        string $slug,
        array $slots,
        array $parentChain,
        string $sectionId,
        array $beforeSectionValues,
        array $afterSectionValues,
        callable $resolve,
        array &$connected,
        array &$changed,
        array &$exceptions,
        array &$detachedCopies,
        array &$effectiveByPlacement,
        array &$affectedPlacements,
    ): void {
        foreach ($slots as $slotName => $slot) {
            foreach ($slot->placements as $placement) {
                $chain = [...$parentChain, $placement->instance];
                $placementKey = "{$nodeId}:{$placement->instance}";

                if ($placement->preset === null && ($placement->origin['detachedFrom'] ?? null) === $sectionId) {
                    $res = $resolve($placement, []);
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
                    if (! in_array($slug, $connected, true)) {
                        $connected[] = $slug;
                    }

                    $before = $resolve($placement, $beforeSectionValues);
                    $after = $resolve($placement, $afterSectionValues);

                    $beforeVal = $before['present'] ? $before['value'] : null;
                    $afterVal = $after['present'] ? $after['value'] : null;
                    $didChange = $beforeVal !== $afterVal;

                    $effectiveByPlacement[$placementKey] = $afterVal;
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
                        if (! in_array($slug, $changed, true)) {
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
                            'valueAfterReset' => $after['valueAfterReset'],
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
                        beforeSectionValues: $beforeSectionValues,
                        afterSectionValues: $afterSectionValues,
                        resolve: $resolve,
                        connected: $connected,
                        changed: $changed,
                        exceptions: $exceptions,
                        detachedCopies: $detachedCopies,
                        effectiveByPlacement: $effectiveByPlacement,
                        affectedPlacements: $affectedPlacements,
                    );
                }
            }
        }
    }
}
