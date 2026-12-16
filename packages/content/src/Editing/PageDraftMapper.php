<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Studio\Pickup\Queries\RecordSnapshot;

/**
 * Bidirectional adapter between server DraftDocument and Filament Builder FormState.
 *
 * Guarantees:
 * - Zero-diff round-trip when form is opened and saved without changes (inherited values are never materialized).
 * - Server-known fields absent from an older form survive untouched.
 * - Client-injected unknown fields are rejected (422).
 * - Explicit 0, false, null, [] are distinguished from omitted/inherited values.
 * - Reordering preserves placement IDs; copying allocates fresh unique IDs for all copied/nested placements.
 * - Detaching a shared section materializes allowed resolved values and removes preset link with origin metadata.
 */
final class PageDraftMapper
{
    /**
     * @param array<string, array<string, mixed>> $extraBlockSchemas
     * @param array<string, array<string, mixed>> $sharedSections
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, array<string, mixed>> $themeDefaultsByBlock
     * @param array<string, mixed> $previewSharedSections
     */
    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly ResolveField $resolveField = new ResolveField(),
        private readonly array $extraBlockSchemas = [],
        private readonly array $sharedSections = [],
        private readonly array $lockedValuesByInstance = [],
        private readonly array $themeDefaultsByBlock = [],
        private readonly array $previewSharedSections = [],
        private readonly ?RecordSnapshot $pickupSnapshot = null,
    ) {}

    /**
     * Converts a server DraftDocument into a sparse FormState DTO for Filament Builder.
     *
     * @param array<string, list<string>> $visibleFieldsByBlock Optional subset of fields an older form knows how to render
     * @param list<string> $hiddenInstances Placements hidden from current viewer (IDs still reserved on server)
     * @param array<string, array<string, mixed>> $sharedSectionsOverride
     * @param array<string, array<string, mixed>> $lockedOverride
     * @param array<string, array<string, mixed>> $previewSharedOverride
     */
    public function toForm(
        SiteScope $scope,
        Viewer $viewer,
        DraftDocument $document,
        array $visibleFieldsByBlock = [],
        array $hiddenInstances = [],
        array $sharedSectionsOverride = [],
        array $lockedOverride = [],
        array $previewSharedOverride = [],
        ?RecordSnapshot $pickupSnapshot = null,
    ): FormState {
        if ($document->key->scope != $scope) {
            throw new ContentException('site_mismatch', 404, 'DraftDocument scope does not match SiteScope.');
        }

        $sections = $sharedSectionsOverride !== [] ? $sharedSectionsOverride : $this->sharedSections;
        $locked = $lockedOverride !== [] ? $lockedOverride : $this->lockedValuesByInstance;
        $previewSections = $previewSharedOverride !== [] ? $previewSharedOverride : $this->previewSharedSections;
        $snapshot = $pickupSnapshot ?? $this->pickupSnapshot;
        $hiddenSet = array_fill_keys($hiddenInstances, true);

        $pickupSnapshots = [];
        $slots = [];
        $sectionValues = [];
        $menuItems = [];
        $slug = null;
        $seo = [];

        if ($document->body instanceof PageBody) {
            $slug = $document->body->slug;
            $seo = $document->body->seo;
            foreach ($document->body->slots as $slotName => $slot) {
                $slots[$slotName] = $this->mapSlotToForm(
                    slot: $slot,
                    visibleFieldsByBlock: $visibleFieldsByBlock,
                    hiddenSet: $hiddenSet,
                    sections: $sections,
                    locked: $locked,
                    previewSections: $previewSections,
                    snapshot: $snapshot,
                    pickupSnapshots: $pickupSnapshots,
                );
            }
        } elseif ($document->body instanceof SectionBody) {
            $sectionValues = $document->body->values;
        } elseif ($document->body instanceof MenuBody) {
            $menuItems = array_map(static fn (InternalLink $i): array => $i->toArray(), $document->body->items);
        }

        return new FormState(
            nodeId: $document->key->nodeId,
            locale: $document->key->locale,
            kind: $document->kind,
            expectedVersion: $document->version,
            baseRevision: $document->baseRevision,
            schemaRef: $this->registry->releaseId,
            slots: $slots,
            sectionValues: $sectionValues,
            menuItems: $menuItems,
            visibleFieldsByBlock: $visibleFieldsByBlock,
            hiddenInstances: $hiddenInstances,
            pickupSnapshots: $pickupSnapshots,
            slug: $slug,
            seo: $seo,
        );
    }

    /**
     * Diffs edited FormState against server DraftDocument by placement ID and emits a minimal DraftPatch.
     *
     * @param array<string, array<string, mixed>> $sharedSectionsOverride
     * @param array<string, array<string, mixed>> $lockedOverride
     */
    public function patch(
        SiteScope $scope,
        Viewer $viewer,
        FormState $form,
        DraftDocument $base,
        string $operationKey = '',
        array $sharedSectionsOverride = [],
        array $lockedOverride = [],
    ): DraftPatch {
        if ($base->key->scope != $scope) {
            throw new ContentException('site_mismatch', 404, 'Base DraftDocument scope mismatch.');
        }
        if ($form->nodeId !== $base->key->nodeId || $form->locale !== $base->key->locale) {
            throw new ContentException('document_key_mismatch', 422, 'FormState nodeId/locale does not match base document.');
        }

        $sections = $sharedSectionsOverride !== [] ? $sharedSectionsOverride : $this->sharedSections;
        $locked = $lockedOverride !== [] ? $lockedOverride : $this->lockedValuesByInstance;
        $operations = [];

        if ($base->body instanceof PageBody) {
            $baseIndex = $this->indexPlacements($base->body->slots);
            $usedIds = array_fill_keys(array_keys($baseIndex), true);
            $hiddenSet = array_fill_keys($form->hiddenInstances, true);

            foreach ($form->slots as $slotName => $formItems) {
                $baseSlot = $base->body->slots[$slotName] ?? new Slot($slotName, []);
                $baseVisibleOrder = [];
                $baseSlotMap = [];
                foreach ($baseSlot->placements as $p) {
                    $baseSlotMap[$p->instance] = $p;
                    if (!isset($hiddenSet[$p->instance])) {
                        $baseVisibleOrder[] = $p->instance;
                    }
                }

                $nextVisibleOrder = [];
                $seenFormInstances = [];

                foreach ($formItems as $item) {
                    $action = (string) ($item['action'] ?? 'keep');
                    $instance = (string) ($item['instance'] ?? '');

                    if ($action === 'delete') {
                        if ($instance === '' || !isset($baseSlotMap[$instance])) {
                            throw new ContentException('unknown_instance', 422, "Cannot delete unknown placement '{$instance}'.");
                        }
                        if (isset($hiddenSet[$instance])) {
                            throw new ContentException('forbidden', 403, "Cannot delete hidden placement '{$instance}'.");
                        }
                        $operations[] = [
                            'op' => 'delete',
                            'slot' => $slotName,
                            'instance' => $instance,
                            'expectedParent' => $slotName,
                        ];
                        continue;
                    }

                    if ($action === 'add') {
                        $blockType = (string) ($item['type'] ?? '');
                        $schema = $this->blockSchema($blockType);
                        $allowedSlots = (array) ($schema['allowedSlots'] ?? ['main']);
                        if (!in_array($slotName, $allowedSlots, true)) {
                            throw new ContentException('forbidden_slot', 422, "Block '{$blockType}' is forbidden in slot '{$slotName}'.");
                        }
                        $newId = $this->allocateInstanceId($blockType, $usedIds);
                        $overrides = $this->extractExplicitOverrides($item['fields'] ?? [], $schema, [], $newId, false);
                        $variant = isset($item['variant']) && is_string($item['variant']) ? $item['variant'] : null;
                        $preset = isset($item['preset']) && is_string($item['preset']) ? $item['preset'] : null;

                        $operations[] = [
                            'op' => 'add',
                            'slot' => $slotName,
                            'instance' => $newId,
                            'type' => $blockType,
                            'schemaVersion' => (int) ($schema['schemaVersion'] ?? 1),
                            'variant' => $variant,
                            'preset' => $preset,
                            'overrides' => $overrides,
                        ];
                        $nextVisibleOrder[] = $newId;
                        continue;
                    }

                    if ($action === 'copy') {
                        $sourceId = (string) ($item['sourceInstance'] ?? $instance);
                        if ($sourceId === '' || !isset($baseIndex[$sourceId])) {
                            throw new ContentException('unknown_instance', 422, "Cannot copy unknown placement '{$sourceId}'.");
                        }
                        if (isset($hiddenSet[$sourceId])) {
                            throw new ContentException('forbidden', 403, "Cannot copy hidden placement '{$sourceId}'.");
                        }
                        $sourcePlacement = $baseIndex[$sourceId]['placement'];
                        $newId = $this->allocateInstanceId($sourcePlacement->type, $usedIds);
                        $childMap = $this->allocateNestedCopyIds($sourcePlacement, $usedIds);

                        $operations[] = [
                            'op' => 'copy',
                            'slot' => $slotName,
                            'sourceInstance' => $sourceId,
                            'newInstance' => $newId,
                            'childInstanceMap' => $childMap,
                        ];
                        $nextVisibleOrder[] = $newId;
                        continue;
                    }

                    if ($instance === '' || !isset($baseSlotMap[$instance])) {
                        throw new ContentException('unknown_instance', 422, "Placement '{$instance}' does not exist in slot '{$slotName}'.");
                    }
                    if (isset($hiddenSet[$instance])) {
                        throw new ContentException('forbidden', 403, "Hidden placement '{$instance}' cannot be modified by form.");
                    }
                    if (isset($seenFormInstances[$instance])) {
                        throw new ContentException('duplicate_instance', 422, "Duplicate placement '{$instance}' in FormState.");
                    }
                    $seenFormInstances[$instance] = true;
                    $nextVisibleOrder[] = $instance;

                    $basePlacement = $baseSlotMap[$instance];
                    $schema = $this->blockSchema($basePlacement->type);
                    $lockedFields = $locked[$instance] ?? [];

                    if ($action === 'detach') {
                        if ($basePlacement->preset === null) {
                            throw new ContentException('not_linked_section', 422, "Placement '{$instance}' is not linked to a shared section.");
                        }
                        $sectionData = $sections[$basePlacement->preset] ?? null;
                        if (!is_array($sectionData)) {
                            throw new ContentException('unknown_section', 422, "Shared section '{$basePlacement->preset}' not found.");
                        }
                        $expectedSectionVersion = $item['expectedSectionVersion'] ?? null;
                        $actualSectionVersion = $sectionData['revision'] ?? ($sectionData['version'] ?? null);
                        if ($expectedSectionVersion !== null && $actualSectionVersion !== null && $expectedSectionVersion !== $actualSectionVersion) {
                            throw new ContentException('stale_section', 409, 'Shared section version changed before detach.');
                        }
                        $sectionValues = is_array($sectionData['values'] ?? null) ? $sectionData['values'] : $sectionData;
                        $materialized = $basePlacement->overrides;
                        $allowedFields = (array) ($schema['fields'] ?? []);
                        foreach ($sectionValues as $fk => $fv) {
                            if (array_key_exists($fk, $allowedFields) && !array_key_exists($fk, $materialized)) {
                                $materialized[$fk] = $fv;
                            }
                        }
                        $operations[] = [
                            'op' => 'detach',
                            'slot' => $slotName,
                            'instance' => $instance,
                            'expectedSectionVersion' => $actualSectionVersion,
                            'materializedOverrides' => $materialized,
                            'origin' => [
                                'detachedFrom' => $basePlacement->preset,
                                'sourceRevision' => $actualSectionVersion,
                            ],
                        ];
                        continue;
                    }

                    // Variant diff
                    if (array_key_exists('variant', $item) && $item['variant'] !== $basePlacement->variant) {
                        $allowedVariants = (array) ($schema['allowedVariants'] ?? ['default']);
                        if ($item['variant'] !== null && !in_array($item['variant'], $allowedVariants, true)) {
                            throw new ContentException(
                                'unknown_variant',
                                422,
                                "Unknown variant '{$item['variant']}' for block '{$basePlacement->type}'.",
                                [['field' => "{$instance}.variant", 'code' => 'unknown_variant']],
                            );
                        }
                        $operations[] = [
                            'op' => 'set_variant',
                            'instance' => $instance,
                            'variant' => $item['variant'],
                        ];
                    }

                    // Field diffs (only inspect fields submitted by the form — untouched server fields survive!)
                    $formFields = $item['fields'] ?? [];
                    if (!is_array($formFields)) {
                        throw new ContentException('invalid_fields', 422, "Invalid fields map for '{$instance}'.");
                    }

                    $allowedSchemaFields = (array) ($schema['fields'] ?? []);
                    foreach ($formFields as $fieldId => $fieldEntry) {
                        if (!is_string($fieldId) || !array_key_exists($fieldId, $allowedSchemaFields)) {
                            throw new ContentException(
                                'unknown_field',
                                422,
                                "Unknown field '{$fieldId}' on block '{$basePlacement->type}'.",
                                [['field' => "{$instance}.{$fieldId}", 'code' => 'unknown_field']],
                            );
                        }

                        if (!is_array($fieldEntry)) {
                            throw new ContentException('invalid_field_entry', 422, "Field '{$fieldId}' entry must be an array.");
                        }

                        $mode = (string) ($fieldEntry['mode'] ?? 'inherit');
                        $dirty = (bool) ($fieldEntry['dirty'] ?? false);
                        $hasBaseLocal = array_key_exists($fieldId, $basePlacement->overrides);
                        $baseLocalVal = $hasBaseLocal ? $basePlacement->overrides[$fieldId] : null;
                        $isLocked = array_key_exists($fieldId, $lockedFields);

                        if ($mode === 'reset') {
                            if ($isLocked) {
                                throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
                            }
                            if ($hasBaseLocal) {
                                $operations[] = [
                                    'op' => 'reset_field',
                                    'instance' => $instance,
                                    'fieldId' => $fieldId,
                                ];
                            }
                            continue;
                        }

                        if ($mode === 'inherit') {
                            // Never materialize an inherited value even if the old form echoed its displayed value!
                            if ($dirty && $hasBaseLocal) {
                                if ($isLocked) {
                                    throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
                                }
                                $operations[] = [
                                    'op' => 'reset_field',
                                    'instance' => $instance,
                                    'fieldId' => $fieldId,
                                ];
                            }
                            continue;
                        }

                        if ($mode === 'explicit_null' || $mode === 'local') {
                            $submittedVal = $mode === 'explicit_null' ? null : ($fieldEntry['value'] ?? null);
                            $unchanged = $hasBaseLocal && $baseLocalVal === $submittedVal;

                            // Old form guard: if the field was NOT locally overridden and the form did NOT explicitly mark it dirty,
                            // do not materialize an echoed inherited value.
                            if (!$hasBaseLocal && !$dirty) {
                                continue;
                            }
                            if ($unchanged) {
                                continue;
                            }

                            if ($isLocked) {
                                throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
                            }

                            $fieldSpec = (array) $allowedSchemaFields[$fieldId];
                            if (!FieldSchemaValidator::accepts($fieldSpec, $submittedVal)) {
                                throw new ContentException(
                                    'field_out_of_range',
                                    422,
                                    "field_out_of_range/local/{$fieldId}",
                                    [['field' => "{$instance}.{$fieldId}", 'code' => 'field_out_of_range']],
                                );
                            }

                            $operations[] = [
                                'op' => 'set_field',
                                'instance' => $instance,
                                'fieldId' => $fieldId,
                                'value' => $submittedVal,
                            ];
                            continue;
                        }

                        throw new ContentException('invalid_field_mode', 422, "Unsupported field mode '{$mode}'.");
                    }
                }

                // Emit reorder ONLY if the order of surviving visible placements changed.
                $survivingBaseOrder = array_values(array_filter(
                    $baseVisibleOrder,
                    static fn (string $id): bool => in_array($id, $nextVisibleOrder, true),
                ));
                $survivingNextOrder = array_values(array_filter(
                    $nextVisibleOrder,
                    static fn (string $id): bool => in_array($id, $survivingBaseOrder, true),
                ));
                if ($survivingBaseOrder !== $survivingNextOrder || $nextVisibleOrder !== $baseVisibleOrder) {
                    // Only emit reorder when there's an actual ordering change (pure add/delete order is handled by add/delete).
                    if ($survivingBaseOrder !== $survivingNextOrder) {
                        $operations[] = [
                            'op' => 'reorder',
                            'slot' => $slotName,
                            'order' => $nextVisibleOrder,
                        ];
                    }
                }
            }
        } elseif ($base->body instanceof SectionBody) {
            if ($form->sectionValues !== $base->body->values) {
                $operations[] = [
                    'op' => 'set_section_values',
                    'values' => $form->sectionValues,
                ];
            }
        } elseif ($base->body instanceof MenuBody) {
            $baseItems = array_map(static fn (InternalLink $i): array => $i->toArray(), $base->body->items);
            if ($form->menuItems !== $baseItems) {
                $operations[] = [
                    'op' => 'set_menu_items',
                    'items' => $form->menuItems,
                ];
            }
        }

        $opKey = $operationKey !== '' ? $operationKey : 'op-'.bin2hex(random_bytes(8));

        return new DraftPatch(
            nodeId: $base->key->nodeId,
            locale: $base->key->locale,
            expectedVersion: $form->expectedVersion,
            schemaRef: $form->schemaRef,
            operationKey: $opKey,
            operations: $operations,
            baseRevision: $base->baseRevision,
        );
    }

    /**
     * Applies a DraftPatch onto a server DraftDocument by placement ID, preserving untouched server-known fields.
     *
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     */
    public function applyPatch(
        DraftDocument $base,
        DraftPatch $patch,
        array $lockedValuesByInstance = [],
    ): DraftDocument {
        $locked = $lockedValuesByInstance !== [] ? $lockedValuesByInstance : $this->lockedValuesByInstance;

        if ($base->body instanceof SectionBody) {
            $values = $base->body->values;
            foreach ($patch->operations as $op) {
                if (($op['op'] ?? '') === 'set_section_values' && is_array($op['values'] ?? null)) {
                    $values = $op['values'];
                } else {
                    throw new ContentException('invalid_operation', 422, 'Unsupported operation for section document.');
                }
            }

            return $base->withBody(new SectionBody($values));
        }

        if ($base->body instanceof MenuBody) {
            $items = $base->body->items;
            foreach ($patch->operations as $op) {
                if (($op['op'] ?? '') === 'set_menu_items' && is_array($op['items'] ?? null)) {
                    $items = array_map(static fn (array $row): InternalLink => InternalLink::fromArray($row), $op['items']);
                } else {
                    throw new ContentException('invalid_operation', 422, 'Unsupported operation for menu document.');
                }
            }

            return $base->withBody(new MenuBody($items));
        }

        /** @var PageBody $pageBody */
        $pageBody = $base->body;
        $slots = $pageBody->slots;

        foreach ($patch->operations as $op) {
            $kind = (string) ($op['op'] ?? '');
            match ($kind) {
                'add' => $slots = $this->applyAdd($slots, $op),
                'copy' => $slots = $this->applyCopy($slots, $op),
                'detach' => $slots = $this->applyDetach($slots, $op),
                'delete' => $slots = $this->applyDelete($slots, $op),
                'set_variant' => $slots = $this->applySetVariant($slots, $op),
                'set_field' => $slots = $this->applySetField($slots, $op, $locked),
                'reset_field' => $slots = $this->applyResetField($slots, $op, $locked),
                'reorder' => $slots = $this->applyReorder($slots, $op),
                default => throw new ContentException('unsupported_operation', 422, "Unsupported patch operation '{$kind}'."),
            };
        }

        return $base->withBody($pageBody->withSlots($slots));
    }

    /**
     * @param array<string, list<string>> $visibleFieldsByBlock
     * @param array<string, bool> $hiddenSet
     * @param array<string, array<string, mixed>> $sections
     * @param array<string, array<string, mixed>> $locked
     * @param array<string, array<string, mixed>> $previewSections
     * @param array<string, array<string, mixed>> $pickupSnapshots
     * @return list<array<string, mixed>>
     */
    private function mapSlotToForm(
        Slot $slot,
        array $visibleFieldsByBlock,
        array $hiddenSet,
        array $sections,
        array $locked,
        array $previewSections,
        ?RecordSnapshot $snapshot,
        array &$pickupSnapshots,
    ): array {
        $items = [];
        foreach ($slot->placements as $placement) {
            if (isset($hiddenSet[$placement->instance])) {
                continue;
            }
            $schema = $this->blockSchema($placement->type);
            $allFields = (array) ($schema['fields'] ?? []);
            $visibleList = $visibleFieldsByBlock[$placement->type] ?? array_keys($allFields);

            $sharedValues = [];
            $previewSharedValues = [];
            if ($placement->preset !== null) {
                if (isset($sections[$placement->preset])) {
                    $sec = $sections[$placement->preset];
                    $sharedValues = is_array($sec['values'] ?? null) ? $sec['values'] : $sec;
                }
                if (isset($previewSections[$placement->preset])) {
                    $psec = $previewSections[$placement->preset];
                    $previewSharedValues = is_array($psec['values'] ?? null) ? $psec['values'] : $psec;
                }
            }
            $themeDefaults = $this->themeDefaultsByBlock[$placement->type] ?? [];
            $lockedFields = $locked[$placement->instance] ?? [];

            $mappedFields = [];
            foreach ($visibleList as $fieldId) {
                if (!array_key_exists($fieldId, $allFields)) {
                    continue;
                }
                $fieldSpec = (array) $allFields[$fieldId];
                $schemaDefault = array_key_exists('default', $fieldSpec) ? [$fieldId => $fieldSpec['default']] : [];
                $layers = [
                    'locked' => $lockedFields,
                    'local' => $placement->overrides,
                    'shared' => $sharedValues,
                    'call' => [],
                    'theme' => $themeDefaults,
                    'schema' => $schemaDefault,
                ];
                $origin = $this->resolveField->explain(
                    $fieldId,
                    $layers,
                    static fn (mixed $v): bool => FieldSchemaValidator::accepts($fieldSpec, $v),
                    $previewSharedValues,
                );

                $hasLocal = array_key_exists($fieldId, $placement->overrides);
                $mode = 'inherit';
                if ($hasLocal) {
                    $mode = $placement->overrides[$fieldId] === null ? 'explicit_null' : 'local';
                }

                $mappedFields[$fieldId] = [
                    'mode' => $mode,
                    'value' => $origin->value,
                    'dirty' => false,
                    'origin' => $origin->toArray(),
                ];
            }

            if ($placement->type === 'studio.pickup-points' && $snapshot !== null) {
                $pickupSnapshots[$placement->instance] = [
                    'revision' => $snapshot->revision,
                    'sourceDigest' => $snapshot->sourceDigest,
                    'itemKeys' => array_values(array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $snapshot->items)),
                    'count' => count($snapshot->items),
                ];
            }

            $nestedFormSlots = [];
            foreach ($placement->slots as $childSlotName => $childSlot) {
                $nestedFormSlots[$childSlotName] = $this->mapSlotToForm(
                    slot: $childSlot,
                    visibleFieldsByBlock: $visibleFieldsByBlock,
                    hiddenSet: $hiddenSet,
                    sections: $sections,
                    locked: $locked,
                    previewSections: $previewSections,
                    snapshot: $snapshot,
                    pickupSnapshots: $pickupSnapshots,
                );
            }

            $items[] = [
                'action' => 'keep',
                'instance' => $placement->instance,
                'type' => $placement->type,
                'schemaVersion' => $placement->schemaVersion,
                'variant' => $placement->variant,
                'preset' => $placement->preset,
                'origin' => $placement->origin,
                'fields' => $mappedFields,
                'slots' => $nestedFormSlots,
            ];
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function blockSchema(string $blockType): array
    {
        if (isset($this->extraBlockSchemas[$blockType])) {
            return $this->extraBlockSchemas[$blockType];
        }
        if (isset($this->registry->blocks[$blockType])) {
            return $this->registry->blocks[$blockType]->toEditorDescriptor();
        }

        throw new ContentException('unknown_block', 422, "Unknown block type '{$blockType}'.");
    }

    /**
     * @param array<string, Slot> $slots
     * @return array<string, array{slot: string, placement: Placement}>
     */
    private function indexPlacements(array $slots): array
    {
        $index = [];
        foreach ($slots as $slotName => $slot) {
            foreach ($slot->placements as $p) {
                $index[$p->instance] = ['slot' => $slotName, 'placement' => $p];
                if ($p->slots !== []) {
                    $index += $this->indexPlacements($p->slots);
                }
            }
        }
        return $index;
    }

    /** @param array<string, bool> $usedIds */
    private function allocateInstanceId(string $blockType, array &$usedIds): string
    {
        $prefix = str_replace('.', '-', $blockType);
        $prefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'blk';
        $prefix = substr($prefix, 0, 24);
        do {
            $candidate = $prefix.'-'.bin2hex(random_bytes(4));
        } while (isset($usedIds[$candidate]));
        $usedIds[$candidate] = true;

        return $candidate;
    }

    /**
     * Allocates fresh unique IDs for all nested placements inside a copied placement.
     *
     * @param array<string, bool> $usedIds
     * @return array<string, string> oldInstance => newInstance
     */
    private function allocateNestedCopyIds(Placement $source, array &$usedIds): array
    {
        $map = [];
        foreach ($source->slots as $childSlot) {
            foreach ($childSlot->placements as $child) {
                $map[$child->instance] = $this->allocateInstanceId($child->type, $usedIds);
                $map += $this->allocateNestedCopyIds($child, $usedIds);
            }
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $formFields
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $lockedFields
     * @return array<string, mixed>
     */
    private function extractExplicitOverrides(
        array $formFields,
        array $schema,
        array $lockedFields,
        string $instance,
        bool $allowInheritSkip = true,
    ): array {
        $allowed = (array) ($schema['fields'] ?? []);
        $overrides = [];
        foreach ($formFields as $fieldId => $entry) {
            if (!is_string($fieldId) || !array_key_exists($fieldId, $allowed)) {
                throw new ContentException('unknown_field', 422, "Unknown field '{$fieldId}' on '{$instance}'.");
            }
            if (is_array($entry) && array_key_exists('mode', $entry)) {
                $mode = (string) $entry['mode'];
                if ($mode === 'inherit' || $mode === 'reset') {
                    if ($allowInheritSkip) {
                        continue;
                    }
                    continue;
                }
                $val = $mode === 'explicit_null' ? null : ($entry['value'] ?? null);
            } else {
                $val = $entry;
            }
            if (array_key_exists($fieldId, $lockedFields)) {
                throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
            }
            if (!FieldSchemaValidator::accepts((array) $allowed[$fieldId], $val)) {
                throw new ContentException('field_out_of_range', 422, "field_out_of_range/local/{$fieldId}");
            }
            $overrides[$fieldId] = $val;
        }
        return $overrides;
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyAdd(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $slot = $slots[$slotName] ?? new Slot($slotName, []);
        $placement = new Placement(
            instance: (string) $op['instance'],
            type: (string) $op['type'],
            schemaVersion: (int) ($op['schemaVersion'] ?? 1),
            variant: isset($op['variant']) && is_string($op['variant']) ? $op['variant'] : null,
            preset: isset($op['preset']) && is_string($op['preset']) ? $op['preset'] : null,
            overrides: is_array($op['overrides'] ?? null) ? $op['overrides'] : [],
        );
        $list = $slot->placements;
        $list[] = $placement;
        $slots[$slotName] = new Slot($slotName, $list);
        return $slots;
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyCopy(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $sourceId = (string) ($op['sourceInstance'] ?? '');
        $newId = (string) ($op['newInstance'] ?? '');
        /** @var array<string, string> $childMap */
        $childMap = is_array($op['childInstanceMap'] ?? null) ? $op['childInstanceMap'] : [];

        $index = $this->indexPlacements($slots);
        if (!isset($index[$sourceId])) {
            throw new ContentException('unknown_instance', 422, "Source placement '{$sourceId}' not found for copy.");
        }
        $source = $index[$sourceId]['placement'];
        $cloned = $this->clonePlacementWithIds($source, $newId, $childMap);

        $slot = $slots[$slotName] ?? new Slot($slotName, []);
        $list = [];
        $inserted = false;
        foreach ($slot->placements as $p) {
            $list[] = $p;
            if ($p->instance === $sourceId) {
                $list[] = $cloned;
                $inserted = true;
            }
        }
        if (!$inserted) {
            $list[] = $cloned;
        }
        $slots[$slotName] = new Slot($slotName, $list);
        return $slots;
    }

    /** @param array<string, string> $childMap */
    private function clonePlacementWithIds(Placement $source, string $newId, array $childMap): Placement
    {
        $clonedSlots = [];
        foreach ($source->slots as $childSlotName => $childSlot) {
            $clonedChildren = [];
            foreach ($childSlot->placements as $child) {
                $childNewId = $childMap[$child->instance] ?? ($child->instance.'-copy-'.bin2hex(random_bytes(3)));
                $clonedChildren[] = $this->clonePlacementWithIds($child, $childNewId, $childMap);
            }
            $clonedSlots[$childSlotName] = new Slot($childSlotName, $clonedChildren);
        }

        // Preserve preset link until explicit detach; copy overrides cleanly.
        return new Placement(
            instance: $newId,
            type: $source->type,
            schemaVersion: $source->schemaVersion,
            variant: $source->variant,
            preset: $source->preset,
            overrides: $source->overrides,
            slots: $clonedSlots,
            origin: ['copiedFrom' => $source->instance],
        );
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyDetach(array $slots, array $op): array
    {
        $instance = (string) ($op['instance'] ?? '');
        $materialized = is_array($op['materializedOverrides'] ?? null) ? $op['materializedOverrides'] : [];
        $origin = is_array($op['origin'] ?? null) ? $op['origin'] : null;

        return $this->mapPlacementById($slots, $instance, static fn (Placement $p): Placement => new Placement(
            instance: $p->instance,
            type: $p->type,
            schemaVersion: $p->schemaVersion,
            variant: $p->variant,
            preset: null,
            overrides: $materialized,
            slots: $p->slots,
            origin: $origin,
        ));
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyDelete(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $instance = (string) ($op['instance'] ?? '');
        if (!isset($slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not found.");
        }
        $found = false;
        $next = [];
        foreach ($slots[$slotName]->placements as $p) {
            if ($p->instance === $instance) {
                $found = true;
                continue;
            }
            $next[] = $p;
        }
        if (!$found) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found for delete.");
        }
        $slots[$slotName] = new Slot($slotName, $next);
        return $slots;
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applySetVariant(array $slots, array $op): array
    {
        $instance = (string) ($op['instance'] ?? '');
        $variant = isset($op['variant']) && is_string($op['variant']) ? $op['variant'] : null;
        return $this->mapPlacementById($slots, $instance, static fn (Placement $p): Placement => $p->withVariant($variant));
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @param array<string, array<string, mixed>> $locked
     * @return array<string, Slot>
     */
    private function applySetField(array $slots, array $op, array $locked): array
    {
        $instance = (string) ($op['instance'] ?? '');
        $fieldId = (string) ($op['fieldId'] ?? '');
        $value = $op['value'] ?? null;

        if (isset($locked[$instance]) && array_key_exists($fieldId, $locked[$instance])) {
            throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
        }

        return $this->mapPlacementById($slots, $instance, static function (Placement $p) use ($fieldId, $value): Placement {
            $overrides = $p->overrides;
            $overrides[$fieldId] = $value;
            return $p->withOverrides($overrides);
        });
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @param array<string, array<string, mixed>> $locked
     * @return array<string, Slot>
     */
    private function applyResetField(array $slots, array $op, array $locked): array
    {
        $instance = (string) ($op['instance'] ?? '');
        $fieldId = (string) ($op['fieldId'] ?? '');

        if (isset($locked[$instance]) && array_key_exists($fieldId, $locked[$instance])) {
            throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
        }

        return $this->mapPlacementById($slots, $instance, static function (Placement $p) use ($fieldId): Placement {
            $overrides = $p->overrides;
            unset($overrides[$fieldId]);
            return $p->withOverrides($overrides);
        });
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyReorder(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $order = is_array($op['order'] ?? null) ? $op['order'] : [];
        if (!isset($slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not found.");
        }
        $byId = [];
        foreach ($slots[$slotName]->placements as $p) {
            $byId[$p->instance] = $p;
        }

        $reordered = [];
        $placed = [];
        foreach ($order as $id) {
            if (!is_string($id) || !isset($byId[$id])) {
                throw new ContentException('unknown_instance', 422, "Cannot reorder unknown placement '{$id}'.");
            }
            if (isset($placed[$id])) {
                throw new ContentException('duplicate_instance', 422, "Duplicate placement '{$id}' in reorder.");
            }
            $reordered[] = $byId[$id];
            $placed[$id] = true;
        }
        // Preserve any hidden placements untouched at the end.
        foreach ($slots[$slotName]->placements as $p) {
            if (!isset($placed[$p->instance])) {
                $reordered[] = $p;
            }
        }
        $slots[$slotName] = new Slot($slotName, $reordered);
        return $slots;
    }

    /**
     * @param array<string, Slot> $slots
     * @param callable(Placement): Placement $transform
     * @return array<string, Slot>
     */
    private function mapPlacementById(array $slots, string $instance, callable $transform): array
    {
        $found = false;
        $updated = $this->mapPlacementRecursive($slots, $instance, $transform, $found);
        if (!$found) {
            throw new ContentException(
                'unknown_instance',
                422,
                "Placement '{$instance}' not found in document.",
                [['field' => $instance, 'code' => 'unknown_instance']],
            );
        }
        return $updated;
    }

    /**
     * @param array<string, Slot> $slots
     * @param callable(Placement): Placement $transform
     * @return array<string, Slot>
     */
    private function mapPlacementRecursive(array $slots, string $instance, callable $transform, bool &$found): array
    {
        $out = [];
        foreach ($slots as $name => $slot) {
            $nextPlacements = [];
            foreach ($slot->placements as $p) {
                if ($p->instance === $instance) {
                    $found = true;
                    $nextPlacements[] = $transform($p);
                } else {
                    if ($p->slots !== []) {
                        $childSlots = $this->mapPlacementRecursive($p->slots, $instance, $transform, $found);
                        $p = $p->withSlots($childSlots);
                    }
                    $nextPlacements[] = $p;
                }
            }
            $out[$name] = new Slot($name, $nextPlacements);
        }
        return $out;
    }
}
