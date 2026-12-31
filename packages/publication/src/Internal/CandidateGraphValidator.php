<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\Slot;
use Flex\Publication\Exceptions\PublicationException;

/**
 * Validates full candidate graph integrity across pages, shared sections, and menus
 * (dangling parents/sections/nodes/menus, cycles, and duplicate placement instance IDs).
 */
final class CandidateGraphValidator
{
    /**
     * @param  array<string, array<string, Revision>>  $revs
     */
    public function validate(array $revs): void
    {
        /** @var array<string, array<string, Revision>> $byLocale */
        $byLocale = [];
        foreach ($revs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                $byLocale[$locale][$nodeId] = $rev;
            }
        }

        foreach ($byLocale as $locale => $nodes) {
            // 1. Page parent checks (dangling parent + cycle detection).
            foreach ($nodes as $nodeId => $rev) {
                if (! $rev->body instanceof PageBody) {
                    continue;
                }
                if ($rev->body->parentId !== null) {
                    $parent = $nodes[$rev->body->parentId] ?? null;
                    if ($parent === null || $parent->kind !== NodeKind::Page) {
                        throw new PublicationException(
                            'dangling_parent',
                            422,
                            "Page '{$nodeId}' ({$locale}) references missing parent '{$rev->body->parentId}'.",
                            ['nodeId' => $nodeId, 'locale' => $locale, 'parentId' => $rev->body->parentId],
                        );
                    }
                }
                // Cycle check on parent chain.
                $visited = [$nodeId => true];
                $cursor = $rev->body->parentId;
                while ($cursor !== null) {
                    if (isset($visited[$cursor])) {
                        throw new PublicationException(
                            'page_cycle',
                            422,
                            "Cycle detected in page parent chain at '{$cursor}' ({$locale}).",
                            ['nodeId' => $nodeId, 'locale' => $locale, 'cycleAt' => $cursor],
                        );
                    }
                    $visited[$cursor] = true;
                    $parentRev = $nodes[$cursor] ?? null;
                    $cursor = ($parentRev !== null && $parentRev->body instanceof PageBody) ? $parentRev->body->parentId : null;
                }

                // Placement checks: unique instance IDs, valid preset references, valid internal node links.
                $seenInstances = [];
                $this->validatePageSlots($nodeId, $locale, $rev->body->slots, $nodes, $seenInstances);
            }

            // 2. Section checks (dangling preset + section cycle detection).
            foreach ($nodes as $nodeId => $rev) {
                if (! $rev->body instanceof SectionBody) {
                    continue;
                }
                $visited = [$nodeId => true];
                $cursor = is_string($rev->body->values['preset'] ?? null) ? $rev->body->values['preset'] : null;
                while ($cursor !== null) {
                    if (isset($visited[$cursor])) {
                        throw new PublicationException(
                            'section_cycle',
                            422,
                            "Cycle detected in shared section chain at '{$cursor}' ({$locale}).",
                            ['sectionId' => $nodeId, 'locale' => $locale, 'cycleAt' => $cursor],
                        );
                    }
                    $targetRev = $nodes[$cursor] ?? null;
                    if ($targetRev === null || $targetRev->kind !== NodeKind::Section) {
                        throw new PublicationException(
                            'dangling_section',
                            422,
                            "Section '{$nodeId}' ({$locale}) references missing section '{$cursor}'.",
                            ['sectionId' => $nodeId, 'locale' => $locale, 'target' => $cursor],
                        );
                    }
                    $visited[$cursor] = true;
                    $cursor = ($targetRev->body instanceof SectionBody && is_string($targetRev->body->values['preset'] ?? null))
                        ? $targetRev->body->values['preset']
                        : null;
                }
            }

            // 3. Menu checks (menu links must target an existing published page in the candidate!).
            foreach ($nodes as $nodeId => $rev) {
                if (! $rev->body instanceof MenuBody) {
                    continue;
                }
                foreach ($rev->body->items as $idx => $item) {
                    if ($item->targetNodeId !== null) {
                        $target = $nodes[$item->targetNodeId] ?? null;
                        if ($target === null || $target->kind !== NodeKind::Page) {
                            throw new PublicationException(
                                'dangling_menu_target',
                                422,
                                "Menu '{$nodeId}' item {$idx} references unpublished or missing page '{$item->targetNodeId}'.",
                                ['menuId' => $nodeId, 'locale' => $locale, 'targetNodeId' => $item->targetNodeId],
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  array<string, Revision>  $localeNodes
     * @param  array<string, true>  $seenInstances
     */
    private function validatePageSlots(
        string $nodeId,
        string $locale,
        array $slots,
        array $localeNodes,
        array &$seenInstances,
    ): void {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if (isset($seenInstances[$placement->instance])) {
                    throw new PublicationException(
                        'duplicate_instance',
                        422,
                        "Duplicate instance '{$placement->instance}' in page '{$nodeId}' ({$locale}).",
                        ['nodeId' => $nodeId, 'locale' => $locale, 'instance' => $placement->instance],
                    );
                }
                $seenInstances[$placement->instance] = true;

                if ($placement->preset !== null) {
                    $section = $localeNodes[$placement->preset] ?? null;
                    if ($section === null || $section->kind !== NodeKind::Section) {
                        throw new PublicationException(
                            'dangling_section',
                            422,
                            "Placement '{$placement->instance}' on '{$nodeId}' references missing section '{$placement->preset}'.",
                            ['nodeId' => $nodeId, 'locale' => $locale, 'instance' => $placement->instance, 'preset' => $placement->preset],
                        );
                    }
                }

                foreach ($placement->overrides as $fieldId => $val) {
                    if (is_array($val) && is_string($val['nodeId'] ?? null)) {
                        $target = $localeNodes[$val['nodeId']] ?? null;
                        if ($target === null || $target->kind !== NodeKind::Page) {
                            throw new PublicationException(
                                'dangling_node_reference',
                                422,
                                "Placement '{$placement->instance}' field '{$fieldId}' on '{$nodeId}' references missing page '{$val['nodeId']}'.",
                                ['nodeId' => $nodeId, 'locale' => $locale, 'instance' => $placement->instance, 'target' => $val['nodeId']],
                            );
                        }
                    }
                }

                if ($placement->slots !== []) {
                    $this->validatePageSlots($nodeId, $locale, $placement->slots, $localeNodes, $seenInstances);
                }
            }
        }
    }
}
