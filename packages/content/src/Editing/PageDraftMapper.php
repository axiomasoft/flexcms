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
use FlexCMS\Content\Preview\BlockPreviewRegistry;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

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
        private readonly ?object $pickupSnapshot = null,
        private readonly ?BlockPreviewRegistry $previewRegistry = null,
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
        ?object $pickupSnapshot = null,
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
            $visibleSectionFields = $visibleFieldsByBlock['section']
                ?? ($visibleFieldsByBlock[$document->key->nodeId] ?? null);
            if (is_array($visibleSectionFields)) {
                foreach ($visibleSectionFields as $sf) {
                    if (array_key_exists($sf, $document->body->values)) {
                        $sectionValues[$sf] = $document->body->values[$sf];
                    }
                }
            } else {
                $sectionValues = $document->body->values;
            }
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
            parentId: $document->body instanceof PageBody ? $document->body->parentId : null,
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
            $metadata = ['op' => 'set_page_metadata'];
            if ($form->parentId !== $base->body->parentId) {
                $metadata['parentId'] = $form->parentId;
            }
            if ($form->slug !== null && $form->slug !== $base->body->slug) {
                $metadata['slug'] = $form->slug;
            }
            foreach ($form->seo as $field => $value) {
                if (!array_key_exists($field, $base->body->seo) || $base->body->seo[$field] !== $value) {
                    $metadata['seo'][$field] = $value;
                }
            }
            if (count($metadata) > 1) {
                $operations[] = $metadata;
            }
            $baseIndex = $this->indexPlacements($base->body->slots);
            $usedIds = array_fill_keys(array_keys($baseIndex), true);
            $hiddenSet = array_fill_keys($form->hiddenInstances, true);

            $this->diffSlots(
                formSlots: $form->slots,
                baseSlots: $base->body->slots,
                parentInstance: null,
                allowedSlotNames: array_keys($base->body->slots),
                baseIndex: $baseIndex,
                usedIds: $usedIds,
                hiddenSet: $hiddenSet,
                sections: $sections,
                locked: $locked,
                operations: $operations,
            );
        } elseif ($base->body instanceof SectionBody) {
            $allowedSectionFields = $this->collectAllowedSectionFields();
            foreach ($form->sectionValues as $fieldId => $submitted) {
                if (!is_string($fieldId) || ($fieldId !== 'preset' && !array_key_exists($fieldId, $allowedSectionFields))) {
                    throw new ContentException(
                        'unknown_field',
                        422,
                        "Unknown section field '{$fieldId}'.",
                        [['field' => $fieldId, 'code' => 'unknown_field']],
                    );
                }
                if (is_array($submitted) && ($submitted['mode'] ?? null) === 'reset') {
                    if (array_key_exists($fieldId, $base->body->values)) {
                        $operations[] = [
                            'op' => 'unset_section_field',
                            'fieldId' => $fieldId,
                        ];
                    }
                    continue;
                }
                $val = (is_array($submitted) && array_key_exists('mode', $submitted) && array_key_exists('value', $submitted))
                    ? $submitted['value']
                    : $submitted;
                if (!array_key_exists($fieldId, $base->body->values) || $base->body->values[$fieldId] !== $val) {
                    $operations[] = [
                        'op' => 'set_section_field',
                        'fieldId' => $fieldId,
                        'value' => $val,
                    ];
                }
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
     * Validates every operation against block/section schemas BEFORE mutating, and materializes detach on the server.
     *
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, array<string, mixed>> $sharedSections
     */
    public function applyPatch(
        DraftDocument $base,
        DraftPatch $patch,
        array $lockedValuesByInstance = [],
        array $sharedSections = [],
    ): DraftDocument {
        $locked = $lockedValuesByInstance !== [] ? $lockedValuesByInstance : $this->lockedValuesByInstance;
        $sections = $sharedSections !== [] ? $sharedSections : $this->sharedSections;

        if ($base->body instanceof SectionBody) {
            $values = $base->body->values;
            $allowedSectionFields = $this->collectAllowedSectionFields();
            foreach ($patch->operations as $op) {
                $opKind = (string) ($op['op'] ?? '');
                if ($opKind === 'set_section_field') {
                    $fieldId = $op['fieldId'] ?? null;
                    if (!is_string($fieldId) || ($fieldId !== 'preset' && !array_key_exists($fieldId, $allowedSectionFields))) {
                        throw new ContentException('unknown_field', 422, "Unknown section field '{$fieldId}'.", [['field' => (string) $fieldId, 'code' => 'unknown_field']]);
                    }
                    if (!array_key_exists('value', $op)) {
                        throw new ContentException('invalid_operation', 422, 'set_section_field requires value.');
                    }
                    $values[$fieldId] = $op['value'];
                } elseif ($opKind === 'unset_section_field') {
                    $fieldId = $op['fieldId'] ?? null;
                    if (!is_string($fieldId) || ($fieldId !== 'preset' && !array_key_exists($fieldId, $allowedSectionFields))) {
                        throw new ContentException('unknown_field', 422, "Unknown section field '{$fieldId}'.", [['field' => (string) $fieldId, 'code' => 'unknown_field']]);
                    }
                    unset($values[$fieldId]);
                } elseif ($opKind === 'set_section_values' && is_array($op['values'] ?? null)) {
                    // Sparse merge (never blind-replace untouched server keys) + validate every submitted key!
                    foreach ($op['values'] as $fieldId => $val) {
                        if (!is_string($fieldId) || ($fieldId !== 'preset' && !array_key_exists($fieldId, $allowedSectionFields))) {
                            throw new ContentException('unknown_field', 422, "Unknown section field '{$fieldId}'.", [['field' => (string) $fieldId, 'code' => 'unknown_field']]);
                        }
                        $values[$fieldId] = $val;
                    }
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
                    $items = MenuBody::fromArray(['items' => $op['items']])->items;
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
                'detach' => $slots = $this->applyDetach($slots, $op, $sections),
                'delete' => $slots = $this->applyDelete($slots, $op),
                'set_variant' => $slots = $this->applySetVariant($slots, $op),
                'set_field' => $slots = $this->applySetField($slots, $op, $locked),
                'reset_field' => $slots = $this->applyResetField($slots, $op, $locked),
                'reorder' => $slots = $this->applyReorder($slots, $op),
                'set_page_metadata' => $pageBody = $this->applyPageMetadata($pageBody, $op),
                default => throw new ContentException('unsupported_operation', 422, "Unsupported patch operation '{$kind}'."),
            };
        }

        return $base->withBody($pageBody->withSlots($slots));
    }

    /**
     * Browser IDs name operations in this request only. Allocate permanent IDs under
     * SaveDraft's locks, after its replay check, then use the ordinary operation path.
     *
     * @param array<string, array<string, mixed>> $locked
     * @param array<string, array<string, mixed>> $sections
     */
    public function applyExternalPatch(DraftDocument $base, DraftPatch $patch, array $locked = [], array $sections = []): DraftDocument
    {
        if (!$base->body instanceof PageBody) {
            return $this->applyPatch($base, $patch, $locked, $sections);
        }
        $usedIds = array_fill_keys(array_keys($this->indexPlacements($base->body->slots)), true);
        $aliases = [];
        $bind = static function (mixed $alias, string $id) use (&$aliases, &$usedIds): void {
            if ($alias === null) { return; }
            if (!is_string($alias) || $alias === '' || isset($aliases[$alias]) || isset($usedIds[$alias])) {
                throw new ContentException('invalid_instance_alias', 422, 'New placement aliases must be unique within the request.');
            }
            $aliases[$alias] = $id;
        };
        $working = $base;
        foreach ($patch->operations as $op) {
            if (!is_array($op)) {
                throw new ContentException('invalid_operation', 422, 'Operation must be an object.');
            }
            $kind = $op['op'] ?? '';
            // Resolve references before binding the newly created placement's alias.
            foreach (['instance', 'sourceInstance', 'parentInstance', 'afterInstance'] as $field) {
                if ($field === 'instance' && $kind === 'add') { continue; }
                if (isset($op[$field]) && is_string($op[$field])) {
                    $op[$field] = $aliases[$op[$field]] ?? $op[$field];
                }
            }
            if (isset($op['order']) && is_array($op['order'])) {
                $op['order'] = array_map(static fn ($id) => is_string($id) ? ($aliases[$id] ?? $id) : $id, $op['order']);
            }
            if ($kind === 'add') {
                $type = is_string($op['type'] ?? null) ? $op['type'] : '';
                $this->blockSchema($type);
                $id = $this->allocateInstanceId($type, $usedIds);
                $bind($op['instance'] ?? null, $id);
                $op['instance'] = $id;
            } elseif ($kind === 'copy') {
                $index = $this->indexPlacements($working->body->slots);
                $source = is_string($op['sourceInstance'] ?? null) ? ($index[$op['sourceInstance']]['placement'] ?? null) : null;
                if ($source === null) {
                    throw new ContentException('unknown_instance', 422, 'Copy source is unavailable.');
                }
                $id = $this->allocateInstanceId($source->type, $usedIds);
                $bind($op['newInstance'] ?? null, $id);
                $op['newInstance'] = $id;
                $children = $this->allocateNestedCopyIds($source, $usedIds);
                $clientChildren = $op['childInstanceMap'] ?? [];
                if (!is_array($clientChildren)) {
                    throw new ContentException('invalid_instance_alias', 422, 'Child aliases must be a map.');
                }
                foreach ($clientChildren as $sourceId => $alias) {
                    $sourceId = $aliases[$sourceId] ?? $sourceId;
                    if (!isset($children[$sourceId])) {
                        throw new ContentException('unknown_instance', 422, 'Unknown child in copy operation.');
                    }
                    $bind($alias, $children[$sourceId]);
                }
                $op['childInstanceMap'] = $children;
            }
            $normalized = new DraftPatch($patch->nodeId, $patch->locale, $patch->expectedVersion,
                $patch->schemaRef, $patch->operationKey, [$op]);
            $working = $this->applyPatch($working, $normalized, $locked, $sections);
        }
        return $working;
    }

    private function applyPageMetadata(PageBody $body, array $op): PageBody
    {
        foreach (array_keys($op) as $field) {
            if (!in_array($field, ['op', 'slug', 'seo', 'parentId'], true)) {
                throw new ContentException('unknown_field', 422, 'Unknown page metadata field.');
            }
        }
        // Validate only the supplied changes, preserving readable W1 metadata on sparse patches.
        $changes = app(PageMetadataInput::class)->validate(array_diff_key($op, ['op' => true]));
        return new PageBody(array_key_exists('parentId', $changes) ? $changes['parentId'] : $body->parentId, $changes['slug'] ?? $body->slug,
            array_replace($body->seo, $changes['seo'] ?? []), $body->slots);
    }

    /**
     * Recursively diffs FormState slots against server DraftDocument slots (top-level and nested child slots).
     *
     * @param array<string, list<array<string, mixed>>> $formSlots
     * @param array<string, Slot> $baseSlots
     * @param ?list<string> $allowedSlotNames
     * @param array<string, array{slot: string, placement: Placement}> $baseIndex
     * @param array<string, bool> $usedIds
     * @param array<string, bool> $hiddenSet
     * @param array<string, array<string, mixed>> $sections
     * @param array<string, array<string, mixed>> $locked
     * @param list<array<string, mixed>> $operations
     */
    private function diffSlots(
        array $formSlots,
        array $baseSlots,
        ?string $parentInstance,
        ?array $allowedSlotNames,
        array $baseIndex,
        array &$usedIds,
        array $hiddenSet,
        array $sections,
        array $locked,
        array &$operations,
    ): void {
        foreach ($formSlots as $slotName => $formItems) {
            if ($allowedSlotNames !== null && !in_array($slotName, $allowedSlotNames, true)) {
                throw new ContentException('forbidden_slot', 422, "Slot '{$slotName}' is not declared on parent placement.");
            }
            if (!is_array($formItems)) {
                throw new ContentException('invalid_slots', 422, "Slot '{$slotName}' must be a list.");
            }

            $baseSlot = $baseSlots[$slotName] ?? new Slot($slotName, []);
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
            $prevVisibleId = null;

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
                    $op = [
                        'op' => 'delete',
                        'slot' => $slotName,
                        'instance' => $instance,
                        'expectedParent' => $parentInstance ?? $slotName,
                    ];
                    if ($parentInstance !== null) {
                        $op['parentInstance'] = $parentInstance;
                    }
                    $operations[] = $op;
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

                    $op = [
                        'op' => 'add',
                        'slot' => $slotName,
                        'instance' => $newId,
                        'type' => $blockType,
                        'schemaVersion' => (int) ($schema['schemaVersion'] ?? 1),
                        'variant' => $variant,
                        'preset' => $preset,
                        'overrides' => $overrides,
                        'afterInstance' => $prevVisibleId,
                    ];
                    if ($parentInstance !== null) {
                        $op['parentInstance'] = $parentInstance;
                    }
                    $operations[] = $op;
                    $nextVisibleOrder[] = $newId;
                    $prevVisibleId = $newId;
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

                    $op = [
                        'op' => 'copy',
                        'slot' => $slotName,
                        'sourceInstance' => $sourceId,
                        'newInstance' => $newId,
                        'childInstanceMap' => $childMap,
                        'afterInstance' => $prevVisibleId,
                    ];
                    if ($parentInstance !== null) {
                        $op['parentInstance'] = $parentInstance;
                    }
                    $operations[] = $op;
                    $nextVisibleOrder[] = $newId;
                    $prevVisibleId = $newId;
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
                $prevVisibleId = $instance;

                $basePlacement = $baseSlotMap[$instance];
                $schema = $this->blockSchema($basePlacement->type);
                $lockedFields = $locked[$instance] ?? [];

                if ($action === 'detach') {
                    if ($basePlacement->preset === null) {
                        throw new ContentException('not_linked_section', 422, "Placement '{$instance}' is not linked to a shared section.");
                    }
                    $expectedSectionVersion = $item['expectedSectionVersion'] ?? ($item['sectionVersion'] ?? null);
                    if ($expectedSectionVersion === null || $expectedSectionVersion === '') {
                        throw new ContentException(
                            'missing_section_version',
                            422,
                            "expectedSectionVersion is required to detach placement '{$instance}'.",
                            [['field' => "{$instance}.expectedSectionVersion", 'code' => 'missing_section_version']],
                        );
                    }
                    $sectionData = $sections[$basePlacement->preset] ?? null;
                    if (!is_array($sectionData)) {
                        throw new ContentException('unknown_section', 422, "Shared section '{$basePlacement->preset}' not found.");
                    }
                    $actualSectionVersion = $sectionData['revision'] ?? ($sectionData['version'] ?? null);
                    if ($actualSectionVersion === null || (string) $expectedSectionVersion !== (string) $actualSectionVersion) {
                        throw new ContentException(
                            'stale_section',
                            409,
                            'Shared section version changed before detach.',
                            [['field' => "{$instance}.preset", 'code' => 'stale_section']],
                        );
                    }
                    $op = [
                        'op' => 'detach',
                        'slot' => $slotName,
                        'instance' => $instance,
                        'expectedSectionVersion' => (string) $expectedSectionVersion,
                    ];
                    if ($parentInstance !== null) {
                        $op['parentInstance'] = $parentInstance;
                    }
                    $operations[] = $op;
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

                        // Skip UNTOUCHED locked fields so editing a sibling field preserves hidden local overrides!
                        if ($isLocked) {
                            $echoedLockedOrBase = !$dirty
                                && ($submittedVal === $lockedFields[$fieldId] || ($hasBaseLocal && $submittedVal === $baseLocalVal));
                            if ($echoedLockedOrBase) {
                                continue;
                            }
                            throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
                        }

                        $unchanged = $hasBaseLocal && $baseLocalVal === $submittedVal;

                        if (!$hasBaseLocal && !$dirty) {
                            continue;
                        }
                        if ($unchanged) {
                            continue;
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

                // Recursively diff nested child slots!
                $childFormSlots = $item['slots'] ?? [];
                if (is_array($childFormSlots) && $childFormSlots !== []) {
                    $childAllowed = (array) ($schema['childSlots'] ?? []);
                    $this->diffSlots(
                        formSlots: $childFormSlots,
                        baseSlots: $basePlacement->slots,
                        parentInstance: $instance,
                        allowedSlotNames: $childAllowed,
                        baseIndex: $baseIndex,
                        usedIds: $usedIds,
                        hiddenSet: $hiddenSet,
                        sections: $sections,
                        locked: $locked,
                        operations: $operations,
                    );
                }
            }

            // Emit reorder if surviving visible order changed (pure add/copy positions are already handled via afterInstance).
            $survivingBaseOrder = array_values(array_filter(
                $baseVisibleOrder,
                static fn (string $id): bool => in_array($id, $nextVisibleOrder, true),
            ));
            $survivingNextOrder = array_values(array_filter(
                $nextVisibleOrder,
                static fn (string $id): bool => in_array($id, $survivingBaseOrder, true),
            ));
            if ($survivingBaseOrder !== $survivingNextOrder) {
                $op = [
                    'op' => 'reorder',
                    'slot' => $slotName,
                    'order' => $nextVisibleOrder,
                ];
                if ($parentInstance !== null) {
                    $op['parentInstance'] = $parentInstance;
                }
                $operations[] = $op;
            }
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function collectAllowedSectionFields(): array
    {
        $fields = [];
        $allSchemas = [];
        foreach ($this->registry->blocks as $spec) {
            $allSchemas[] = $spec->toEditorDescriptor();
        }
        foreach ($this->extraBlockSchemas as $schema) {
            $allSchemas[] = $schema;
        }
        foreach ($allSchemas as $schema) {
            foreach ((array) ($schema['fields'] ?? []) as $fieldId => $fieldSpec) {
                if (!is_string($fieldId) || !is_array($fieldSpec)) {
                    continue;
                }
                if (isset($fieldSpec['allowedLayers']) && is_array($fieldSpec['allowedLayers']) && !in_array('shared', $fieldSpec['allowedLayers'], true)) {
                    continue;
                }
                $fields[$fieldId][] = $fieldSpec;
            }
        }
        return $fields;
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
        ?object $snapshot,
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
                $layers = array_intersect_key($layers, array_fill_keys($fieldSpec['allowedLayers'] ?? array_keys($layers), true));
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
                    'spec' => $fieldSpec,
                ];
            }

            if ($snapshot !== null) {
                $previewRegistry = $this->previewRegistry;
                if ($previewRegistry === null && function_exists('app') && app()->bound(BlockPreviewRegistry::class)) {
                    $previewRegistry = app(BlockPreviewRegistry::class);
                }
                $described = $previewRegistry?->for($placement->type)?->describeSnapshot($snapshot);
                if ($described !== null) {
                    $pickupSnapshots[$placement->instance] = $described;
                }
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

            $sectionVersion = null;
            if ($placement->preset !== null && isset($sections[$placement->preset])) {
                $secMeta = $sections[$placement->preset];
                $sectionVersion = $secMeta['revision'] ?? ($secMeta['version'] ?? null);
            }

            $items[] = [
                'action' => 'keep',
                'instance' => $placement->instance,
                'type' => $placement->type,
                'schemaVersion' => $placement->schemaVersion,
                'variant' => $placement->variant,
                'preset' => $placement->preset,
                'sectionVersion' => $sectionVersion,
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
        $parentInstance = isset($op['parentInstance']) && is_string($op['parentInstance']) ? $op['parentInstance'] : null;
        $blockType = (string) ($op['type'] ?? '');
        $schema = $this->blockSchema($blockType);
        $allowedSlots = (array) ($schema['allowedSlots'] ?? ['main']);
        if (!in_array($slotName, $allowedSlots, true)) {
            throw new ContentException('forbidden_slot', 422, "Block '{$blockType}' is forbidden in slot '{$slotName}'.");
        }
        $overrides = is_array($op['overrides'] ?? null) ? $op['overrides'] : [];
        $allowedFields = (array) ($schema['fields'] ?? []);
        foreach ($overrides as $fk => $fv) {
            if (!is_string($fk) || !array_key_exists($fk, $allowedFields)) {
                throw new ContentException('unknown_field', 422, "Unknown field '{$fk}' on block '{$blockType}'.");
            }
            if (!FieldSchemaValidator::accepts((array) $allowedFields[$fk], $fv)) {
                throw new ContentException('field_out_of_range', 422, "field_out_of_range/local/{$fk}");
            }
        }

        $placement = new Placement(
            instance: (string) ($op['instance'] ?? ''),
            type: $blockType,
            schemaVersion: (int) ($op['schemaVersion'] ?? ($schema['schemaVersion'] ?? 1)),
            variant: isset($op['variant']) && is_string($op['variant']) ? $op['variant'] : null,
            preset: isset($op['preset']) && is_string($op['preset']) ? $op['preset'] : null,
            overrides: $overrides,
        );

        $hasAfter = array_key_exists('afterInstance', $op);
        $afterInstance = $hasAfter && is_string($op['afterInstance']) ? $op['afterInstance'] : null;

        return $this->transformSlot($slots, $slotName, $parentInstance, static function (Slot $slot) use ($placement, $hasAfter, $afterInstance): Slot {
            $list = $slot->placements;
            if (!$hasAfter) {
                $list[] = $placement;
                return new Slot($slot->name, $list);
            }
            if ($afterInstance === null) {
                array_unshift($list, $placement);
                return new Slot($slot->name, $list);
            }
            $next = [];
            $inserted = false;
            foreach ($list as $existing) {
                $next[] = $existing;
                if ($existing->instance === $afterInstance) {
                    $next[] = $placement;
                    $inserted = true;
                }
            }
            if (!$inserted) {
                $next[] = $placement;
            }
            return new Slot($slot->name, $next);
        });
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyCopy(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $parentInstance = isset($op['parentInstance']) && is_string($op['parentInstance']) ? $op['parentInstance'] : null;
        $sourceId = (string) ($op['sourceInstance'] ?? '');
        $newId = (string) ($op['newInstance'] ?? '');
        /** @var array<string, string> $childMap */
        $childMap = is_array($op['childInstanceMap'] ?? null) ? $op['childInstanceMap'] : [];

        $index = $this->indexPlacements($slots);
        if (!isset($index[$sourceId])) {
            throw new ContentException('unknown_instance', 422, "Source placement '{$sourceId}' not found for copy.");
        }
        $source = $index[$sourceId]['placement'];
        $schema = $this->blockSchema($source->type);
        $allowedSlots = (array) ($schema['allowedSlots'] ?? ['main']);
        if (!in_array($slotName, $allowedSlots, true)) {
            throw new ContentException('forbidden_slot', 422, "Block '{$source->type}' is forbidden in slot '{$slotName}'.");
        }
        $cloned = $this->clonePlacementWithIds($source, $newId, $childMap);

        $hasAfter = array_key_exists('afterInstance', $op);
        $afterInstance = $hasAfter && is_string($op['afterInstance']) ? $op['afterInstance'] : null;

        return $this->transformSlot($slots, $slotName, $parentInstance, static function (Slot $slot) use ($cloned, $sourceId, $hasAfter, $afterInstance): Slot {
            $list = [];
            $inserted = false;
            if ($hasAfter) {
                if ($afterInstance === null) {
                    return new Slot($slot->name, [$cloned, ...$slot->placements]);
                }
                foreach ($slot->placements as $p) {
                    $list[] = $p;
                    if ($p->instance === $afterInstance) {
                        $list[] = $cloned;
                        $inserted = true;
                    }
                }
            } else {
                foreach ($slot->placements as $p) {
                    $list[] = $p;
                    if ($p->instance === $sourceId) {
                        $list[] = $cloned;
                        $inserted = true;
                    }
                }
            }
            if (!$inserted) {
                $list[] = $cloned;
            }
            return new Slot($slot->name, $list);
        });
    }

    /** @param array<string, string> $childMap */
    private function clonePlacementWithIds(Placement $source, string $newId, array $childMap): Placement
    {
        $clonedSlots = [];
        foreach ($source->slots as $childSlotName => $childSlot) {
            $clonedChildren = [];
            foreach ($childSlot->placements as $child) {
                $childNewId = $childMap[$child->instance] ?? throw new ContentException('missing_copy_id', 422, 'Copy requires a server ID for every child.');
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
     * Server-side verified detach: requires expectedSectionVersion, compares against current shared section
     * version (409 stale_section on mismatch), and materializes allowed values ON THE SERVER.
     *
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @param array<string, array<string, mixed>> $sharedSections
     * @return array<string, Slot>
     */
    private function applyDetach(array $slots, array $op, array $sharedSections): array
    {
        $instance = (string) ($op['instance'] ?? '');
        $expectedVersion = $op['expectedSectionVersion'] ?? null;
        if ($expectedVersion === null || $expectedVersion === '') {
            throw new ContentException(
                'missing_section_version',
                422,
                "expectedSectionVersion is required to detach placement '{$instance}'.",
                [['field' => "{$instance}.expectedSectionVersion", 'code' => 'missing_section_version']],
            );
        }

        return $this->mapPlacementById($slots, $instance, function (Placement $p) use ($expectedVersion, $sharedSections): Placement {
            if ($p->preset === null) {
                throw new ContentException('not_linked_section', 422, "Placement '{$p->instance}' is not linked to a shared section.");
            }
            $sectionData = $sharedSections[$p->preset] ?? null;
            if (!is_array($sectionData)) {
                throw new ContentException('unknown_section', 422, "Shared section '{$p->preset}' not found.");
            }
            $actualVersion = $sectionData['revision'] ?? ($sectionData['version'] ?? null);
            if ($actualVersion === null || (string) $expectedVersion !== (string) $actualVersion) {
                throw new ContentException(
                    'stale_section',
                    409,
                    'Shared section version changed before detach.',
                    [['field' => "{$p->instance}.preset", 'code' => 'stale_section']],
                );
            }

            $schema = $this->blockSchema($p->type);
            $allowedFields = (array) ($schema['fields'] ?? []);
            $sectionValues = is_array($sectionData['values'] ?? null) ? $sectionData['values'] : $sectionData;
            $materialized = $p->overrides;
            foreach ($sectionValues as $fk => $fv) {
                if (is_string($fk) && array_key_exists($fk, $allowedFields) && !array_key_exists($fk, $materialized)
                    && in_array('shared', $allowedFields[$fk]['allowedLayers'] ?? ['shared'], true)) {
                    $materialized[$fk] = $fv;
                }
            }

            return new Placement(
                instance: $p->instance,
                type: $p->type,
                schemaVersion: $p->schemaVersion,
                variant: $p->variant,
                preset: null,
                overrides: $materialized,
                slots: $p->slots,
                origin: [
                    'detachedFrom' => $p->preset,
                    'sourceRevision' => $actualVersion,
                ],
            );
        });
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyDelete(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $parentInstance = isset($op['parentInstance']) && is_string($op['parentInstance']) ? $op['parentInstance'] : null;
        $instance = (string) ($op['instance'] ?? '');

        return $this->transformSlot($slots, $slotName, $parentInstance, static function (Slot $slot) use ($instance): Slot {
            $found = false;
            $next = [];
            foreach ($slot->placements as $p) {
                if ($p->instance === $instance) {
                    $found = true;
                    continue;
                }
                $next[] = $p;
            }
            if (!$found) {
                throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found for delete.");
            }
            return new Slot($slot->name, $next);
        }, requireExistingSlot: true);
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
        return $this->mapPlacementById($slots, $instance, function (Placement $p) use ($variant): Placement {
            $schema = $this->blockSchema($p->type);
            $allowedVariants = (array) ($schema['allowedVariants'] ?? ['default']);
            if ($variant !== null && !in_array($variant, $allowedVariants, true)) {
                throw new ContentException(
                    'unknown_variant',
                    422,
                    "Unknown variant '{$variant}' for block '{$p->type}'.",
                    [['field' => "{$p->instance}.variant", 'code' => 'unknown_variant']],
                );
            }
            return $p->withVariant($variant);
        });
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
        if (!array_key_exists('value', $op)) {
            throw new ContentException('invalid_operation', 422, 'set_field operation requires value.');
        }
        $value = $op['value'];

        if (isset($locked[$instance]) && array_key_exists($fieldId, $locked[$instance])) {
            throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
        }

        return $this->mapPlacementById($slots, $instance, function (Placement $p) use ($fieldId, $value): Placement {
            $schema = $this->blockSchema($p->type);
            $fields = (array) ($schema['fields'] ?? []);
            if ($fieldId === '' || !array_key_exists($fieldId, $fields)) {
                throw new ContentException(
                    'unknown_field',
                    422,
                    "Unknown field '{$fieldId}' on block '{$p->type}'.",
                    [['field' => "{$p->instance}.{$fieldId}", 'code' => 'unknown_field']],
                );
            }
            if (!FieldSchemaValidator::accepts((array) $fields[$fieldId], $value)) {
                throw new ContentException(
                    'field_out_of_range',
                    422,
                    "field_out_of_range/local/{$fieldId}",
                    [['field' => "{$p->instance}.{$fieldId}", 'code' => 'field_out_of_range']],
                );
            }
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

        return $this->mapPlacementById($slots, $instance, function (Placement $p) use ($fieldId): Placement {
            $schema = $this->blockSchema($p->type);
            $fields = (array) ($schema['fields'] ?? []);
            if ($fieldId === '' || !array_key_exists($fieldId, $fields)) {
                throw new ContentException(
                    'unknown_field',
                    422,
                    "Unknown field '{$fieldId}' on block '{$p->type}'.",
                    [['field' => "{$p->instance}.{$fieldId}", 'code' => 'unknown_field']],
                );
            }
            $overrides = $p->overrides;
            unset($overrides[$fieldId]);
            return $p->withOverrides($overrides);
        });
    }

    /**
     * Reorders visible placements in-place across their original index positions, preserving every
     * hidden/omitted placement at its exact original position in the slot!
     *
     * @param array<string, Slot> $slots
     * @param array<string, mixed> $op
     * @return array<string, Slot>
     */
    private function applyReorder(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $parentInstance = isset($op['parentInstance']) && is_string($op['parentInstance']) ? $op['parentInstance'] : null;
        $order = is_array($op['order'] ?? null) ? $op['order'] : [];

        return $this->transformSlot($slots, $slotName, $parentInstance, static function (Slot $slot) use ($order): Slot {
            $byId = [];
            foreach ($slot->placements as $p) {
                $byId[$p->instance] = $p;
            }

            $placed = [];
            $orderQueue = [];
            foreach ($order as $id) {
                if (!is_string($id) || !isset($byId[$id])) {
                    throw new ContentException('unknown_instance', 422, "Cannot reorder unknown placement '{$id}'.");
                }
                if (isset($placed[$id])) {
                    throw new ContentException('duplicate_instance', 422, "Duplicate placement '{$id}' in reorder.");
                }
                $placed[$id] = true;
                $orderQueue[] = $byId[$id];
            }

            // Fill original visible positions in the new order while leaving hidden placements pinned in-place!
            $qIdx = 0;
            $reordered = [];
            foreach ($slot->placements as $p) {
                if (isset($placed[$p->instance])) {
                    $reordered[] = $orderQueue[$qIdx++];
                } else {
                    $reordered[] = $p;
                }
            }

            return new Slot($slot->name, $reordered);
        }, requireExistingSlot: true);
    }

    /**
     * Transforms a target slot either at page root ($parentInstance === null) or inside a nested placement.
     *
     * @param array<string, Slot> $slots
     * @param callable(Slot): Slot $transform
     * @return array<string, Slot>
     */
    private function transformSlot(
        array $slots,
        string $slotName,
        ?string $parentInstance,
        callable $transform,
        bool $requireExistingSlot = false,
    ): array {
        if ($parentInstance === null) {
            if ($requireExistingSlot && !isset($slots[$slotName])) {
                throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not found.");
            }
            $slot = $slots[$slotName] ?? new Slot($slotName, []);
            $slots[$slotName] = $transform($slot);
            return $slots;
        }

        return $this->mapPlacementById($slots, $parentInstance, static function (Placement $p) use ($slotName, $transform, $requireExistingSlot): Placement {
            $childSlots = $p->slots;
            if ($requireExistingSlot && !isset($childSlots[$slotName])) {
                throw new ContentException('unknown_slot', 422, "Nested slot '{$slotName}' not found on '{$p->instance}'.");
            }
            $slot = $childSlots[$slotName] ?? new Slot($slotName, []);
            $childSlots[$slotName] = $transform($slot);
            return $p->withSlots($childSlots);
        });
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
