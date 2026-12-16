<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\PageBody;

/**
 * Computes scope confirmation summary and 4/6 -> 4/8 -> 8/8 snapshots for T11 handoff.
 * Distinguishes connected pages, effectively changed pages, local exceptions, locked exceptions,
 * and detached copies without mutating any published generation.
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
     *     exceptions: list<array{nodeId: string, slug: string, instance: string, reason: string, effectiveValue: mixed, valueAfterReset: mixed}>,
     *     detachedCopies: list<array{nodeId: string, slug: string, instance: string, detachedFrom: string, effectiveValue: mixed}>,
     *     effectiveByPage: array<string, mixed>,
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

        foreach ($pages as $page) {
            if (!$page->body instanceof PageBody) {
                continue;
            }
            foreach ($page->body->slots as $slot) {
                foreach ($slot->placements as $placement) {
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
                            'nodeId' => $page->key->nodeId,
                            'slug' => '/'.$page->body->slug,
                            'instance' => $placement->instance,
                            'detachedFrom' => $sectionId,
                            'effectiveValue' => $res['present'] ? $res['value'] : null,
                        ];
                        continue;
                    }

                    if ($placement->preset !== $sectionId) {
                        continue;
                    }

                    $slug = '/'.$page->body->slug;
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
                    $effectiveByPage[$page->key->nodeId] = $afterVal;

                    if ($beforeVal !== $afterVal) {
                        if (!in_array($slug, $changed, true)) {
                            $changed[] = $slug;
                        }
                    } elseif ($after['present'] && ($after['source'] === 'local' || $after['source'] === 'locked')) {
                        $exceptions[] = [
                            'nodeId' => $page->key->nodeId,
                            'slug' => $slug,
                            'instance' => $placement->instance,
                            'reason' => $after['source'],
                            'effectiveValue' => $afterVal,
                            'valueAfterReset' => $afterSectionValues[$field] ?? null,
                        ];
                    }
                }
            }
        }

        sort($connected, SORT_STRING);
        sort($changed, SORT_STRING);

        $summaryParts = ['Связано '.count($connected).' страницы.'];
        if ($changed !== []) {
            $summaryParts[] = 'Изменится '.count($changed).', '.implode(', ', $changed).'.';
        }
        foreach ($exceptions as $ex) {
            $summaryParts[] = "На {$ex['slug']} оставлено {$ex['effectiveValue']} ({$ex['reason']}).";
        }

        return [
            'section' => $sectionId,
            'field' => $field,
            'connectedPages' => $connected,
            'changedPages' => $changed,
            'exceptions' => $exceptions,
            'detachedCopies' => $detachedCopies,
            'effectiveByPage' => $effectiveByPage,
            'summary' => implode(' ', $summaryParts),
        ];
    }
}
