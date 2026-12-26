<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Sites\SiteScope;

/**
 * Deterministic reference collector producing distinct reference kinds:
 * - file: embedded image fileRef
 * - section: shared preset section
 * - collection: typed collection source (e.g. vendor.collection/city)
 * - node: menu item or internal link target node
 */
final class CollectReferences
{
    public function handle(SiteScope $scope, ValidatedDocument $validated, ?RevisionKey $revisionKey = null): ReferenceSet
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
            foreach ($doc->body->items as $idx => $item) {
                if ($item->targetNodeId !== null) {
                    $entries[] = new ReferenceEntry(
                        sourceKey: $sourceKey,
                        location: ['item' => $idx],
                        fieldId: 'nodeId',
                        kind: 'node',
                        target: $item->targetNodeId,
                        ordinal: ++$ordinal,
                    );
                }
            }
        }

        return new ReferenceSet($entries);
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

                // 2. Field references in deterministic sorted field order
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
}
