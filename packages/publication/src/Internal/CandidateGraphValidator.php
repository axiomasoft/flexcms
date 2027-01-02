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
     * @param  array<string, string>  $aliases  Handle or lowercased UUID => manifest key in $revs.
     */
    public function validate(array $revs, array $aliases = []): void
    {
        /** @var array<string, array<string, Revision>> $byLocale */
        $byLocale = [];
        foreach ($revs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                $byLocale[$locale][strval($nodeId)] = $rev;
            }
        }
        $resolveId = static fn (string $id): string => $aliases[$id] ?? $aliases[strtolower($id)] ?? $id;
        /** @param array<string, Revision> $nodes */
        $lookup = static function (array $nodes, string $id) use ($resolveId): ?Revision {
            $resolved = $resolveId($id);
            $hit = $nodes[$id] ?? $nodes[$resolved] ?? null;

            return $hit instanceof Revision ? $hit : null;
        };

        foreach ($byLocale as $locale => $nodes) {
            // 1. Page parent checks (dangling parent + cycle detection).
            foreach ($nodes as $nodeId => $rev) {
                $nodeKey = strval($nodeId);
                if (! $rev->body instanceof PageBody) {
                    continue;
                }
                if ($rev->body->parentId !== null) {
                    $parent = $lookup($nodes, $rev->body->parentId);
                    if (! $parent instanceof Revision || $parent->kind !== NodeKind::Page) {
                        throw new PublicationException(
                            'dangling_parent',
                            422,
                            "Page '{$nodeKey}' ({$locale}) references missing parent '{$rev->body->parentId}'.",
                            ['nodeId' => $nodeKey, 'locale' => $locale, 'parentId' => $rev->body->parentId],
                        );
                    }
                }
                // Cycle check on parent chain.
                $visited = [$nodeKey => true];
                $cursor = $rev->body->parentId !== null ? $resolveId($rev->body->parentId) : null;
                while ($cursor !== null) {
                    if (isset($visited[$cursor])) {
                        throw new PublicationException(
                            'page_cycle',
                            422,
                            "Cycle detected in page parent chain at '{$cursor}' ({$locale}).",
                            ['nodeId' => $nodeKey, 'locale' => $locale, 'cycleAt' => $cursor],
                        );
                    }
                    $visited[$cursor] = true;
                    $parentRev = $lookup($nodes, $cursor);
                    $nextParent = ($parentRev instanceof Revision && $parentRev->body instanceof PageBody) ? $parentRev->body->parentId : null;
                    $cursor = $nextParent !== null ? $resolveId($nextParent) : null;
                }

                // Placement checks: unique instance IDs, valid preset references, valid internal node links.
                $seenInstances = [];
                $this->validatePageSlots($nodeKey, $locale, $rev->body->slots, $nodes, $seenInstances, $aliases);
            }

            // 2. Section checks (dangling preset + section cycle detection).
            foreach ($nodes as $nodeId => $rev) {
                $nodeKey = strval($nodeId);
                if (! $rev->body instanceof SectionBody) {
                    continue;
                }
                $visited = [$nodeKey => true];
                $rawPreset = is_string($rev->body->values['preset'] ?? null) ? $rev->body->values['preset'] : null;
                $cursor = $rawPreset !== null ? $resolveId($rawPreset) : null;
                while ($cursor !== null) {
                    if (isset($visited[$cursor])) {
                        throw new PublicationException(
                            'section_cycle',
                            422,
                            "Cycle detected in shared section chain at '{$cursor}' ({$locale}).",
                            ['sectionId' => $nodeKey, 'locale' => $locale, 'cycleAt' => $cursor],
                        );
                    }
                    $targetRev = $lookup($nodes, $cursor);
                    if (! $targetRev instanceof Revision || $targetRev->kind !== NodeKind::Section) {
                        throw new PublicationException(
                            'dangling_section',
                            422,
                            "Section '{$nodeKey}' ({$locale}) references missing section '{$cursor}'.",
                            ['sectionId' => $nodeKey, 'locale' => $locale, 'target' => $cursor],
                        );
                    }
                    $visited[$cursor] = true;
                    $nextPreset = ($targetRev->body instanceof SectionBody && is_string($targetRev->body->values['preset'] ?? null))
                        ? $targetRev->body->values['preset']
                        : null;
                    $cursor = $nextPreset !== null ? $resolveId($nextPreset) : null;
                }
            }

            // 3. Menu checks (menu links and nested children must target an existing published page in the candidate!).
            foreach ($nodes as $nodeId => $rev) {
                $nodeKey = strval($nodeId);
                if (! $rev->body instanceof MenuBody) {
                    continue;
                }
                foreach ($rev->body->items as $idx => $item) {
                    if ($item->targetNodeId !== null) {
                        $target = $lookup($nodes, $item->targetNodeId);
                        if (! $target instanceof Revision || $target->kind !== NodeKind::Page) {
                            throw new PublicationException(
                                'dangling_menu_target',
                                422,
                                "Menu '{$nodeKey}' item {$idx} references unpublished or missing page '{$item->targetNodeId}'.",
                                ['menuId' => $nodeKey, 'locale' => $locale, 'targetNodeId' => $item->targetNodeId],
                            );
                        }
                    }
                    foreach ($item->children as $childIdx => $child) {
                        if ($child->targetNodeId !== null) {
                            $target = $lookup($nodes, $child->targetNodeId);
                            if (! $target instanceof Revision || $target->kind !== NodeKind::Page) {
                                throw new PublicationException(
                                    'dangling_menu_target',
                                    422,
                                    "Menu '{$nodeKey}' item {$idx} child {$childIdx} references unpublished or missing page '{$child->targetNodeId}'.",
                                    ['menuId' => $nodeKey, 'locale' => $locale, 'targetNodeId' => $child->targetNodeId],
                                );
                            }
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
     * @param  array<string, string>  $aliases
     */
    private function validatePageSlots(
        string $nodeId,
        string $locale,
        array $slots,
        array $localeNodes,
        array &$seenInstances,
        array $aliases = [],
    ): void {
        $lookup = static function (string $id) use ($localeNodes, $aliases): ?Revision {
            $resolved = $aliases[$id] ?? $aliases[strtolower($id)] ?? $id;

            return $localeNodes[$id] ?? $localeNodes[$resolved] ?? null;
        };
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
                    $section = $lookup($placement->preset);
                    if (! $section instanceof Revision || $section->kind !== NodeKind::Section) {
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
                        $target = $lookup($val['nodeId']);
                        if (! $target instanceof Revision || $target->kind !== NodeKind::Page) {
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
                    $this->validatePageSlots($nodeId, $locale, $placement->slots, $localeNodes, $seenInstances, $aliases);
                }
            }
        }
    }
}
