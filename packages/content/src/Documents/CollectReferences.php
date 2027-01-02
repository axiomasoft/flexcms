<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

use Flex\Foundation\Context\ExecutionContext;

/**
 * Deterministic reference collector producing distinct reference kinds:
 * - file: embedded image fileRef
 * - section: shared preset section or ref {kind, target}
 * - collection: typed collection source (e.g. vendor.collection/city)
 * - node: menu item or internal link target node
 */
final class CollectReferences
{
    public function handle(ExecutionContext $scope, ValidatedDocument $validated, ?RevisionKey $revisionKey = null): ReferenceSet
    {
        $doc = $validated->document;
        $sourceKey = $revisionKey instanceof RevisionKey
            ? $revisionKey->sourceKey($doc->kind)
            : "{$doc->key->nodeId}/d{$doc->version}";

        $entries = [];
        $ordinal = 0;

        if ($doc->body instanceof PageBody) {
            $this->collectFromSlots($doc->body->slots, [], $sourceKey, $entries, $ordinal);
        } elseif ($doc->body instanceof SectionBody) {
            if (isset($doc->body->values['preset']) && is_string($doc->body->values['preset'])) {
                $entries[] = new ReferenceEntry(
                    sourceKey: $sourceKey,
                    location: ['section' => $doc->key->nodeId],
                    fieldId: 'preset',
                    kind: 'section',
                    target: $doc->body->values['preset'],
                    ordinal: ++$ordinal,
                );
            }
        } elseif ($doc->body instanceof MenuBody) {
            $this->collectFromMenuItems($doc->body->items, [], $sourceKey, $entries, $ordinal);
        }

        return new ReferenceSet($entries);
    }

    /**
     * Deterministic multiset-preserving traversal over a raw v2 document JSON array.
     * Supports golden-vector placements (`ref: {kind, target}`, `preset`, `overrides.fileRef`,
     * `overrides.collection`, `overrides.nodeId`, nested `slots`) as well as menu `items`
     * and top-level `preset` fields.
     *
     * @param  array<string, mixed>  $document
     */
    public function collectDocumentArray(array $document, string $sourceKey): ReferenceSet
    {
        $entries = [];
        $ordinal = 0;

        $slots = $document['slots'] ?? null;
        if (is_array($slots)) {
            $this->collectFromRawSlots($slots, [], $sourceKey, $entries, $ordinal);
        }

        $preset = $document['preset'] ?? null;
        if (is_string($preset) && $preset !== '') {
            $entries[] = new ReferenceEntry(
                sourceKey: $sourceKey,
                location: ['section' => (string) ($document['handle'] ?? $document['documentId'] ?? '')],
                fieldId: 'preset',
                kind: 'section',
                target: $preset,
                ordinal: ++$ordinal,
            );
        }

        $items = $document['items'] ?? null;
        if (is_array($items)) {
            $this->collectFromRawMenuItems($items, [], $sourceKey, $entries, $ordinal);
        }

        return new ReferenceSet($entries);
    }

    /**
     * @param  list<InternalLink>  $items
     * @param  list<int>  $path
     * @param  list<ReferenceEntry>  $entries
     */
    private function collectFromMenuItems(array $items, array $path, string $sourceKey, array &$entries, int &$ordinal): void
    {
        foreach ($items as $idx => $item) {
            $itemPath = [...$path, $idx];
            if ($item->targetNodeId !== null) {
                $entries[] = new ReferenceEntry(
                    sourceKey: $sourceKey,
                    location: $path === [] ? ['item' => $idx] : ['item' => $path[0], 'children' => array_slice($itemPath, 1)],
                    fieldId: 'nodeId',
                    kind: 'node',
                    target: $item->targetNodeId,
                    ordinal: ++$ordinal,
                );
            }
            if ($item->children !== []) {
                $this->collectFromMenuItems($item->children, $itemPath, $sourceKey, $entries, $ordinal);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  list<int>  $path
     * @param  list<ReferenceEntry>  $entries
     */
    private function collectFromRawMenuItems(array $items, array $path, string $sourceKey, array &$entries, int &$ordinal): void
    {
        foreach (array_values($items) as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $itemPath = [...$path, $idx];
            $target = $item['nodeId'] ?? ($item['targetNodeId'] ?? null);
            if (is_string($target) && $target !== '') {
                $entries[] = new ReferenceEntry(
                    sourceKey: $sourceKey,
                    location: $path === [] ? ['item' => $idx] : ['item' => $path[0], 'children' => array_slice($itemPath, 1)],
                    fieldId: 'nodeId',
                    kind: 'node',
                    target: $target,
                    ordinal: ++$ordinal,
                );
            }
            if (isset($item['children']) && is_array($item['children'])) {
                $this->collectFromRawMenuItems($item['children'], $itemPath, $sourceKey, $entries, $ordinal);
            }
        }
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  list<string>  $parentChain
     * @param  list<ReferenceEntry>  $entries
     */
    private function collectFromSlots(
        array $slots,
        array $parentChain,
        string $sourceKey,
        array &$entries,
        int &$ordinal,
    ): void {
        foreach ($slots as $slotName => $slot) {
            foreach ($slot->placements as $placement) {
                $chain = [...$parentChain, $placement->instance];
                $location = [
                    'slot' => $slotName,
                    'instanceChain' => $chain,
                ];

                // 1. Shared section reference (kind = section)
                if ($placement->preset !== null) {
                    $entries[] = new ReferenceEntry(
                        sourceKey: $sourceKey,
                        location: $location,
                        fieldId: 'preset',
                        kind: 'section',
                        target: $placement->preset,
                        ordinal: ++$ordinal,
                    );
                }

                // 2. Explicit golden-vector ref: {kind, target}
                if ($placement->ref !== null) {
                    $entries[] = new ReferenceEntry(
                        sourceKey: $sourceKey,
                        location: $location,
                        fieldId: 'ref',
                        kind: $placement->ref['kind'],
                        target: $placement->ref['target'],
                        ordinal: ++$ordinal,
                    );
                }

                // 3. Field references in deterministic sorted field order
                $overrideKeys = array_keys($placement->overrides);
                sort($overrideKeys, SORT_STRING);

                foreach ($overrideKeys as $fieldId) {
                    $val = $placement->overrides[$fieldId];
                    if (is_array($val) && is_string($val['fileRef'] ?? null)) {
                        $entries[] = new ReferenceEntry(
                            sourceKey: $sourceKey,
                            location: $location,
                            fieldId: $fieldId,
                            kind: 'file',
                            target: $val['fileRef'],
                            ordinal: ++$ordinal,
                        );
                    } elseif ($fieldId === 'collection' && is_string($val) && $val !== '') {
                        $entries[] = new ReferenceEntry(
                            sourceKey: $sourceKey,
                            location: $location,
                            fieldId: $fieldId,
                            kind: 'collection',
                            target: "{$placement->type}/{$val}",
                            ordinal: ++$ordinal,
                        );
                    } elseif (is_array($val) && is_string($val['nodeId'] ?? null)) {
                        $entries[] = new ReferenceEntry(
                            sourceKey: $sourceKey,
                            location: $location,
                            fieldId: $fieldId,
                            kind: 'node',
                            target: $val['nodeId'],
                            ordinal: ++$ordinal,
                        );
                    }
                }

                if ($placement->slots !== []) {
                    $this->collectFromSlots($placement->slots, $chain, $sourceKey, $entries, $ordinal);
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $slots
     * @param  list<string>  $parentChain
     * @param  list<ReferenceEntry>  $entries
     */
    private function collectFromRawSlots(
        array $slots,
        array $parentChain,
        string $sourceKey,
        array &$entries,
        int &$ordinal,
    ): void {
        $slotNames = array_map(strval(...), array_keys($slots));
        sort($slotNames, SORT_STRING);

        foreach ($slotNames as $slotName) {
            $placements = $slots[$slotName] ?? null;
            if (! is_array($placements)) {
                continue;
            }
            foreach (array_values($placements) as $placement) {
                if (! is_array($placement)) {
                    continue;
                }
                $instance = is_string($placement['instance'] ?? null) ? $placement['instance'] : '';
                $type = is_string($placement['type'] ?? null) ? $placement['type'] : '';
                $chain = [...$parentChain, $instance];
                $location = [
                    'slot' => $slotName,
                    'instanceChain' => $chain,
                ];

                $preset = $placement['preset'] ?? null;
                if (is_string($preset) && $preset !== '') {
                    $entries[] = new ReferenceEntry(
                        sourceKey: $sourceKey,
                        location: $location,
                        fieldId: 'preset',
                        kind: 'section',
                        target: $preset,
                        ordinal: ++$ordinal,
                    );
                }

                $ref = $placement['ref'] ?? null;
                if (is_array($ref) && is_string($ref['kind'] ?? null) && $ref['kind'] !== '' && is_string($ref['target'] ?? null) && $ref['target'] !== '') {
                    $entries[] = new ReferenceEntry(
                        sourceKey: $sourceKey,
                        location: $location,
                        fieldId: 'ref',
                        kind: $ref['kind'],
                        target: $ref['target'],
                        ordinal: ++$ordinal,
                    );
                }

                $overrides = $placement['overrides'] ?? null;
                if (is_array($overrides)) {
                    $overrideKeys = array_map(strval(...), array_keys($overrides));
                    sort($overrideKeys, SORT_STRING);

                    foreach ($overrideKeys as $fieldId) {
                        $val = $overrides[$fieldId] ?? null;
                        if (is_array($val) && is_string($val['fileRef'] ?? null) && $val['fileRef'] !== '') {
                            $entries[] = new ReferenceEntry(
                                sourceKey: $sourceKey,
                                location: $location,
                                fieldId: $fieldId,
                                kind: 'file',
                                target: $val['fileRef'],
                                ordinal: ++$ordinal,
                            );
                        } elseif ($fieldId === 'collection' && is_string($val) && $val !== '') {
                            $entries[] = new ReferenceEntry(
                                sourceKey: $sourceKey,
                                location: $location,
                                fieldId: $fieldId,
                                kind: 'collection',
                                target: "{$type}/{$val}",
                                ordinal: ++$ordinal,
                            );
                        } elseif (is_array($val) && is_string($val['nodeId'] ?? null) && $val['nodeId'] !== '') {
                            $entries[] = new ReferenceEntry(
                                sourceKey: $sourceKey,
                                location: $location,
                                fieldId: $fieldId,
                                kind: 'node',
                                target: $val['nodeId'],
                                ordinal: ++$ordinal,
                            );
                        }
                    }
                }

                $nestedSlots = $placement['slots'] ?? null;
                if (is_array($nestedSlots) && $nestedSlots !== []) {
                    $this->collectFromRawSlots($nestedSlots, $chain, $sourceKey, $entries, $ordinal);
                }
            }
        }
    }
}
