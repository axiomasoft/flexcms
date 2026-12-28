<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Exceptions\ContentException;

/**
 * Diffs edited FormState slot trees against server PageBody slots into minimal operations,
 * and applies validated page/slot patch operations onto immutable Slot/Placement trees.
 */
final class SlotDiffEngine
{
    public function __construct(
        private readonly FieldValueNormalizer $normalizer,
    ) {}

    /**
     * @param  array<string, list<array<string, mixed>>>  $formSlots
     * @param  array<string, Slot>  $baseSlots
     * @param  ?list<string>  $allowedSlotNames
     * @param  array<string, array{slot: string, placement: Placement}>  $baseIndex
     * @param  array<string, bool>  $usedIds
     * @param  array<string, bool>  $hiddenSet
     * @param  array<string, array<string, mixed>>  $sections
     * @param  array<string, array<string, mixed>>  $locked
     * @param  list<array<string, mixed>>  $operations
     */
    public function diffSlots(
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
            if ($allowedSlotNames !== null && ! in_array($slotName, $allowedSlotNames, true)) {
                throw new ContentException('forbidden_slot', 422, "Slot '{$slotName}' is not declared on parent placement.");
            }

            $baseSlot = $baseSlots[$slotName] ?? new Slot($slotName, []);
            $baseVisibleOrder = [];
            $baseSlotMap = [];
            foreach ($baseSlot->placements as $p) {
                $baseSlotMap[$p->instance] = $p;
                if (! isset($hiddenSet[$p->instance])) {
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
                    if ($instance === '' || ! isset($baseSlotMap[$instance])) {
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
                    $schema = $this->normalizer->blockSchema($blockType);
                    $allowedSlots = (array) ($schema['allowedSlots'] ?? ['main']);
                    if (! in_array($slotName, $allowedSlots, true)) {
                        throw new ContentException('forbidden_slot', 422, "Block '{$blockType}' is forbidden in slot '{$slotName}'.");
                    }
                    $newId = $this->normalizer->allocateInstanceId($blockType, $usedIds);
                    $overrides = $this->normalizer->extractExplicitOverrides($item['fields'] ?? [], $schema, [], $newId);
                    $op = [
                        'op' => 'add',
                        'slot' => $slotName,
                        'instance' => $newId,
                        'type' => $blockType,
                        'schemaVersion' => (int) ($schema['schemaVersion'] ?? 1),
                        'variant' => isset($item['variant']) && is_string($item['variant']) ? $item['variant'] : null,
                        'preset' => isset($item['preset']) && is_string($item['preset']) ? $item['preset'] : null,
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
                    if ($sourceId === '' || ! isset($baseIndex[$sourceId])) {
                        throw new ContentException('unknown_instance', 422, "Cannot copy unknown placement '{$sourceId}'.");
                    }
                    if (isset($hiddenSet[$sourceId])) {
                        throw new ContentException('forbidden', 403, "Cannot copy hidden placement '{$sourceId}'.");
                    }
                    $sourcePlacement = $baseIndex[$sourceId]['placement'];
                    $newId = $this->normalizer->allocateInstanceId($sourcePlacement->type, $usedIds);
                    $op = [
                        'op' => 'copy',
                        'slot' => $slotName,
                        'sourceInstance' => $sourceId,
                        'newInstance' => $newId,
                        'childInstanceMap' => $this->normalizer->allocateNestedCopyIds($sourcePlacement, $usedIds),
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

                if ($instance === '' || ! isset($baseSlotMap[$instance])) {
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
                $schema = $this->normalizer->blockSchema($basePlacement->type);
                $lockedFields = $locked[$instance] ?? [];

                if ($action === 'detach') {
                    $this->appendDetachOp($operations, $basePlacement, $slotName, $parentInstance, $instance, $item, $sections);
                }

                $this->diffVariant($operations, $item, $basePlacement, $schema, $instance);
                $this->diffFields($operations, $item['fields'] ?? [], $basePlacement, $schema, $lockedFields, $instance);

                $childFormSlots = $item['slots'] ?? [];
                if (is_array($childFormSlots) && $childFormSlots !== []) {
                    /** @var list<string> $allowedChildren */
                    $allowedChildren = array_values(array_map('strval', (array) ($schema['childSlots'] ?? [])));
                    $this->diffSlots(
                        formSlots: $childFormSlots,
                        baseSlots: $basePlacement->slots,
                        parentInstance: $instance,
                        allowedSlotNames: $allowedChildren,
                        baseIndex: $baseIndex,
                        usedIds: $usedIds,
                        hiddenSet: $hiddenSet,
                        sections: $sections,
                        locked: $locked,
                        operations: $operations,
                    );
                }
            }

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
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
     * @param  array<string, array<string, mixed>>  $locked
     * @param  array<string, array<string, mixed>>  $sections
     */
    public function applyPageOperation(PageBody &$pageBody, array &$slots, array $op, array $locked, array $sections): void
    {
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

    /**
     * Browser IDs name operations in this request only. Allocate permanent IDs under
     * SaveDraft's locks, after its replay check, then use the ordinary operation path.
     *
     * @param  callable(DraftDocument, DraftPatch, array<string, array<string, mixed>>, array<string, array<string, mixed>>): DraftDocument  $applyPatch
     * @param  array<string, array<string, mixed>>  $locked
     * @param  array<string, array<string, mixed>>  $sections
     */
    public function applyExternalPatch(
        DraftDocument $base,
        DraftPatch $patch,
        callable $applyPatch,
        array $locked = [],
        array $sections = [],
    ): DraftDocument {
        if (! $base->body instanceof PageBody) {
            return $applyPatch($base, $patch, $locked, $sections);
        }
        $usedIds = array_fill_keys(array_keys($this->indexPlacements($base->body->slots)), true);
        $aliases = [];
        $bind = static function (mixed $alias, string $id) use (&$aliases, &$usedIds): void {
            if ($alias === null) {
                return;
            }
            if (! is_string($alias) || $alias === '' || isset($aliases[$alias]) || isset($usedIds[$alias])) {
                throw new ContentException('invalid_instance_alias', 422, 'New placement aliases must be unique within the request.');
            }
            $aliases[$alias] = $id;
        };
        $working = $base;
        foreach ($patch->operations as $op) {
            $kind = $op['op'] ?? '';
            foreach (['instance', 'sourceInstance', 'parentInstance', 'afterInstance'] as $field) {
                if ($field === 'instance' && $kind === 'add') {
                    continue;
                }
                if (isset($op[$field]) && is_string($op[$field])) {
                    $op[$field] = $aliases[$op[$field]] ?? $op[$field];
                }
            }
            if (isset($op['order']) && is_array($op['order'])) {
                $op['order'] = array_map(static fn ($id): mixed => is_string($id) ? ($aliases[$id] ?? $id) : $id, $op['order']);
            }
            if ($kind === 'add') {
                $type = is_string($op['type'] ?? null) ? $op['type'] : '';
                $this->normalizer->blockSchema($type);
                $id = $this->normalizer->allocateInstanceId($type, $usedIds);
                $bind($op['instance'] ?? null, $id);
                $op['instance'] = $id;
            } elseif ($kind === 'copy') {
                if (! $working->body instanceof PageBody) {
                    throw new ContentException('invalid_operation', 422, 'Copy requires a page document.');
                }
                $index = $this->indexPlacements($working->body->slots);
                $source = is_string($op['sourceInstance'] ?? null) ? ($index[$op['sourceInstance']]['placement'] ?? null) : null;
                if ($source === null) {
                    throw new ContentException('unknown_instance', 422, 'Copy source is unavailable.');
                }
                $id = $this->normalizer->allocateInstanceId($source->type, $usedIds);
                $bind($op['newInstance'] ?? null, $id);
                $op['newInstance'] = $id;
                $children = $this->normalizer->allocateNestedCopyIds($source, $usedIds);
                $clientChildren = $op['childInstanceMap'] ?? [];
                if (! is_array($clientChildren)) {
                    throw new ContentException('invalid_instance_alias', 422, 'Child aliases must be a map.');
                }
                foreach ($clientChildren as $sourceId => $alias) {
                    $sourceId = $aliases[$sourceId] ?? $sourceId;
                    if (! isset($children[$sourceId])) {
                        throw new ContentException('unknown_instance', 422, 'Unknown child in copy operation.');
                    }
                    $bind($alias, $children[$sourceId]);
                }
                $op['childInstanceMap'] = $children;
            }
            $normalized = new DraftPatch($patch->nodeId, $patch->locale, $patch->expectedVersion, $patch->schemaRef, $patch->operationKey, [$op]);
            $working = $applyPatch($working, $normalized, $locked, $sections);
        }

        return $working;
    }

    /**
     * @param  array<string, Slot>  $slots
     * @return array<string, array{slot: string, placement: Placement}>
     */
    public function indexPlacements(array $slots): array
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

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $sections
     */
    private function appendDetachOp(
        array &$operations,
        Placement $basePlacement,
        string $slotName,
        ?string $parentInstance,
        string $instance,
        array $item,
        array $sections,
    ): void {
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
        if (! is_array($sectionData)) {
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

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $schema
     */
    private function diffVariant(array &$operations, array $item, Placement $basePlacement, array $schema, string $instance): void
    {
        if (! array_key_exists('variant', $item) || $item['variant'] === $basePlacement->variant) {
            return;
        }
        $allowedVariants = (array) ($schema['allowedVariants'] ?? ['default']);
        if ($item['variant'] !== null && ! in_array($item['variant'], $allowedVariants, true)) {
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

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $lockedFields
     */
    private function diffFields(
        array &$operations,
        mixed $formFields,
        Placement $basePlacement,
        array $schema,
        array $lockedFields,
        string $instance,
    ): void {
        if (! is_array($formFields)) {
            throw new ContentException('invalid_fields', 422, "Invalid fields map for '{$instance}'.");
        }
        $allowedSchemaFields = (array) ($schema['fields'] ?? []);
        foreach ($formFields as $fieldId => $fieldEntry) {
            if (! is_string($fieldId) || ! array_key_exists($fieldId, $allowedSchemaFields)) {
                throw new ContentException(
                    'unknown_field',
                    422,
                    "Unknown field '{$fieldId}' on block '{$basePlacement->type}'.",
                    [['field' => "{$instance}.{$fieldId}", 'code' => 'unknown_field']],
                );
            }
            if (! is_array($fieldEntry)) {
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
                    $operations[] = ['op' => 'reset_field', 'instance' => $instance, 'fieldId' => $fieldId];
                }

                continue;
            }
            if ($mode === 'inherit') {
                if ($dirty && $hasBaseLocal) {
                    if ($isLocked) {
                        throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
                    }
                    $operations[] = ['op' => 'reset_field', 'instance' => $instance, 'fieldId' => $fieldId];
                }

                continue;
            }
            if ($mode === 'explicit_null' || $mode === 'local') {
                $submittedVal = $mode === 'explicit_null' ? null : ($fieldEntry['value'] ?? null);
                if ($isLocked) {
                    $echoedLockedOrBase = ! $dirty
                        && ($submittedVal === $lockedFields[$fieldId] || ($hasBaseLocal && $submittedVal === $baseLocalVal));
                    if ($echoedLockedOrBase) {
                        continue;
                    }
                    throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
                }
                if ((! $hasBaseLocal && ! $dirty) || ($hasBaseLocal && $baseLocalVal === $submittedVal)) {
                    continue;
                }
                if (! FieldSchemaValidator::accepts((array) $allowedSchemaFields[$fieldId], $submittedVal)) {
                    throw new ContentException(
                        'field_out_of_range',
                        422,
                        "field_out_of_range/local/{$fieldId}",
                        [['field' => "{$instance}.{$fieldId}", 'code' => 'field_out_of_range']],
                    );
                }
                $operations[] = ['op' => 'set_field', 'instance' => $instance, 'fieldId' => $fieldId, 'value' => $submittedVal];

                continue;
            }
            throw new ContentException('invalid_field_mode', 422, "Unsupported field mode '{$mode}'.");
        }
    }

    /** @param array<string, mixed> $op */
    private function applyPageMetadata(PageBody $body, array $op): PageBody
    {
        foreach (array_keys($op) as $field) {
            if (! in_array($field, ['op', 'slug', 'seo', 'parentId'], true)) {
                throw new ContentException('unknown_field', 422, 'Unknown page metadata field.');
            }
        }
        $changes = app(PageMetadataInput::class)->validate(array_diff_key($op, ['op' => true]));

        $parentId = array_key_exists('parentId', $changes)
            ? (is_string($changes['parentId']) ? $changes['parentId'] : null)
            : $body->parentId;
        $slug = is_string($changes['slug'] ?? null) ? $changes['slug'] : $body->slug;
        /** @var array<string, mixed> $seoChanges */
        $seoChanges = is_array($changes['seo'] ?? null) ? $changes['seo'] : [];

        return new PageBody(
            $parentId,
            $slug,
            array_replace($body->seo, $seoChanges),
            $body->slots,
        );
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
     * @return array<string, Slot>
     */
    private function applyAdd(array $slots, array $op): array
    {
        $slotName = (string) ($op['slot'] ?? 'main');
        $parentInstance = isset($op['parentInstance']) && is_string($op['parentInstance']) ? $op['parentInstance'] : null;
        $blockType = (string) ($op['type'] ?? '');
        $schema = $this->normalizer->blockSchema($blockType);
        $allowedSlots = (array) ($schema['allowedSlots'] ?? ['main']);
        if (! in_array($slotName, $allowedSlots, true)) {
            throw new ContentException('forbidden_slot', 422, "Block '{$blockType}' is forbidden in slot '{$slotName}'.");
        }
        $overrides = is_array($op['overrides'] ?? null) ? $op['overrides'] : [];
        $allowedFields = (array) ($schema['fields'] ?? []);
        foreach ($overrides as $fk => $fv) {
            if (! is_string($fk) || ! array_key_exists($fk, $allowedFields)) {
                throw new ContentException('unknown_field', 422, "Unknown field '{$fk}' on block '{$blockType}'.");
            }
            if (! FieldSchemaValidator::accepts((array) $allowedFields[$fk], $fv)) {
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
            if (! $hasAfter) {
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
            if (! $inserted) {
                $next[] = $placement;
            }

            return new Slot($slot->name, $next);
        });
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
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
        if (! isset($index[$sourceId])) {
            throw new ContentException('unknown_instance', 422, "Source placement '{$sourceId}' not found for copy.");
        }
        $source = $index[$sourceId]['placement'];
        $schema = $this->normalizer->blockSchema($source->type);
        $allowedSlots = (array) ($schema['allowedSlots'] ?? ['main']);
        if (! in_array($slotName, $allowedSlots, true)) {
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
            if (! $inserted) {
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
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
     * @param  array<string, array<string, mixed>>  $sharedSections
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
            if (! is_array($sectionData)) {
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

            $schema = $this->normalizer->blockSchema($p->type);
            $allowedFields = (array) ($schema['fields'] ?? []);
            $sectionValues = is_array($sectionData['values'] ?? null) ? $sectionData['values'] : $sectionData;
            $materialized = $p->overrides;
            foreach ($sectionValues as $fk => $fv) {
                if (is_string($fk) && array_key_exists($fk, $allowedFields) && ! array_key_exists($fk, $materialized)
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
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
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
            if (! $found) {
                throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found for delete.");
            }

            return new Slot($slot->name, $next);
        }, requireExistingSlot: true);
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
     * @return array<string, Slot>
     */
    private function applySetVariant(array $slots, array $op): array
    {
        $instance = (string) ($op['instance'] ?? '');
        $variant = isset($op['variant']) && is_string($op['variant']) ? $op['variant'] : null;

        return $this->mapPlacementById($slots, $instance, function (Placement $p) use ($variant): Placement {
            $schema = $this->normalizer->blockSchema($p->type);
            $allowedVariants = (array) ($schema['allowedVariants'] ?? ['default']);
            if ($variant !== null && ! in_array($variant, $allowedVariants, true)) {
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
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
     * @param  array<string, array<string, mixed>>  $locked
     * @return array<string, Slot>
     */
    private function applySetField(array $slots, array $op, array $locked): array
    {
        $instance = (string) ($op['instance'] ?? '');
        $fieldId = (string) ($op['fieldId'] ?? '');
        if (! array_key_exists('value', $op)) {
            throw new ContentException('invalid_operation', 422, 'set_field operation requires value.');
        }
        $value = $op['value'];
        if (isset($locked[$instance]) && array_key_exists($fieldId, $locked[$instance])) {
            throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
        }

        return $this->mapPlacementById($slots, $instance, function (Placement $p) use ($fieldId, $value): Placement {
            $schema = $this->normalizer->blockSchema($p->type);
            $fields = (array) ($schema['fields'] ?? []);
            if ($fieldId === '' || ! array_key_exists($fieldId, $fields)) {
                throw new ContentException(
                    'unknown_field',
                    422,
                    "Unknown field '{$fieldId}' on block '{$p->type}'.",
                    [['field' => "{$p->instance}.{$fieldId}", 'code' => 'unknown_field']],
                );
            }
            if (! FieldSchemaValidator::accepts((array) $fields[$fieldId], $value)) {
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
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
     * @param  array<string, array<string, mixed>>  $locked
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
            $schema = $this->normalizer->blockSchema($p->type);
            $fields = (array) ($schema['fields'] ?? []);
            if ($fieldId === '' || ! array_key_exists($fieldId, $fields)) {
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
     * @param  array<string, Slot>  $slots
     * @param  array<string, mixed>  $op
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
                if (! is_string($id) || ! isset($byId[$id])) {
                    throw new ContentException('unknown_instance', 422, "Cannot reorder unknown placement '{$id}'.");
                }
                if (isset($placed[$id])) {
                    throw new ContentException('duplicate_instance', 422, "Duplicate placement '{$id}' in reorder.");
                }
                $placed[$id] = true;
                $orderQueue[] = $byId[$id];
            }
            $qIdx = 0;
            $reordered = [];
            foreach ($slot->placements as $p) {
                $reordered[] = isset($placed[$p->instance]) ? $orderQueue[$qIdx++] : $p;
            }

            return new Slot($slot->name, $reordered);
        }, requireExistingSlot: true);
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  callable(Slot): Slot  $transform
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
            if ($requireExistingSlot && ! isset($slots[$slotName])) {
                throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not found.");
            }
            $slot = $slots[$slotName] ?? new Slot($slotName, []);
            $slots[$slotName] = $transform($slot);

            return $slots;
        }

        return $this->mapPlacementById($slots, $parentInstance, static function (Placement $p) use ($slotName, $transform, $requireExistingSlot): Placement {
            $childSlots = $p->slots;
            if ($requireExistingSlot && ! isset($childSlots[$slotName])) {
                throw new ContentException('unknown_slot', 422, "Nested slot '{$slotName}' not found on '{$p->instance}'.");
            }
            $slot = $childSlots[$slotName] ?? new Slot($slotName, []);
            $childSlots[$slotName] = $transform($slot);

            return $p->withSlots($childSlots);
        });
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  callable(Placement): Placement  $transform
     * @return array<string, Slot>
     */
    private function mapPlacementById(array $slots, string $instance, callable $transform): array
    {
        $found = false;
        $updated = $this->mapPlacementRecursive($slots, $instance, $transform, $found);
        if (! $found) {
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
     * @param  array<string, Slot>  $slots
     * @param  callable(Placement): Placement  $transform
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
                        $p = $p->withSlots($this->mapPlacementRecursive($p->slots, $instance, $transform, $found));
                    }
                    $nextPlacements[] = $p;
                }
            }
            $out[$name] = new Slot($name, $nextPlacements);
        }

        return $out;
    }
}
