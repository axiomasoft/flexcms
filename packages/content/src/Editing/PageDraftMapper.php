<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\GlobalBody;
use Flex\Content\Documents\InternalLink;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Preview\BlockPreviewRegistry;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Data\BlockRegistry;

/**
 * Bidirectional coordinator between server DraftDocument and Filament Builder FormState.
 * Delegates value/schema normalization to FieldValueNormalizer, slot-to-form mapping to
 * SlotFormMapper, and slot diff/patch application to SlotDiffEngine.
 */
final class PageDraftMapper
{
    private readonly FieldValueNormalizer $normalizer;

    private readonly SlotFormMapper $slotFormMapper;

    private readonly SlotDiffEngine $slotDiffEngine;

    /**
     * @param  array<string, array<string, mixed>>  $extraBlockSchemas
     * @param  array<string, array<string, mixed>>  $sharedSections
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     * @param  array<string, mixed>  $previewSharedSections
     */
    public function __construct(
        private readonly BlockRegistry $registry,
        PageMetadataInput $metadata,
        private readonly ResolveField $resolveField = new ResolveField,
        private readonly array $extraBlockSchemas = [],
        private readonly array $sharedSections = [],
        private readonly array $lockedValuesByInstance = [],
        private readonly array $themeDefaultsByBlock = [],
        private readonly array $previewSharedSections = [],
        private readonly ?object $pickupSnapshot = null,
        private readonly ?BlockPreviewRegistry $previewRegistry = null,
        ?FieldValueNormalizer $normalizer = null,
        ?SlotFormMapper $slotFormMapper = null,
        ?SlotDiffEngine $slotDiffEngine = null,
    ) {
        $this->normalizer = $normalizer ?? new FieldValueNormalizer($this->registry, $this->extraBlockSchemas);
        $this->slotFormMapper = $slotFormMapper ?? new SlotFormMapper(
            $this->normalizer,
            $this->resolveField,
            $this->themeDefaultsByBlock,
            $this->previewRegistry,
        );
        $this->slotDiffEngine = $slotDiffEngine ?? new SlotDiffEngine($this->normalizer, $metadata);
    }

    /**
     * Converts a server DraftDocument into a sparse FormState DTO for Filament Builder.
     *
     * @param  array<string, list<string>>  $visibleFieldsByBlock
     * @param  list<string>  $hiddenInstances
     * @param  array<string, array<string, mixed>>  $sharedSectionsOverride
     * @param  array<string, array<string, mixed>>  $lockedOverride
     * @param  array<string, array<string, mixed>>  $previewSharedOverride
     */
    public function toForm(
        ExecutionContext $scope,
        Principal $viewer,
        DraftDocument $document,
        array $visibleFieldsByBlock = [],
        array $hiddenInstances = [],
        array $sharedSectionsOverride = [],
        array $lockedOverride = [],
        array $previewSharedOverride = [],
        ?object $pickupSnapshot = null,
    ): FormState {
        if (! $document->key->scope->equals($scope)) {
            throw new ContentException('site_mismatch', 404, 'DraftDocument scope does not match ExecutionContext.');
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
                $slots[$slotName] = $this->slotFormMapper->mapSlotToForm(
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
     * @param  array<string, array<string, mixed>>  $sharedSectionsOverride
     * @param  array<string, array<string, mixed>>  $lockedOverride
     */
    public function patch(
        ExecutionContext $scope,
        Principal $viewer,
        FormState $form,
        DraftDocument $base,
        string $operationKey = '',
        array $sharedSectionsOverride = [],
        array $lockedOverride = [],
    ): DraftPatch {
        if (! $base->key->scope->equals($scope)) {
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
                if (! array_key_exists($field, $base->body->seo) || $base->body->seo[$field] !== $value) {
                    $metadata['seo'][$field] = $value;
                }
            }
            if (count($metadata) > 1) {
                $operations[] = $metadata;
            }
            $baseIndex = $this->slotDiffEngine->indexPlacements($base->body->slots);
            $usedIds = array_fill_keys(array_keys($baseIndex), true);
            $hiddenSet = array_fill_keys($form->hiddenInstances, true);

            $this->slotDiffEngine->diffSlots(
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
            $this->diffSectionValues($operations, $form->sectionValues, $base->body->values);
        } elseif ($base->body instanceof MenuBody) {
            $baseItems = array_map(static fn (InternalLink $i): array => $i->toArray(), $base->body->items);
            if ($form->menuItems !== $baseItems) {
                $operations[] = ['op' => 'set_menu_items', 'items' => $form->menuItems];
            }
        }

        return new DraftPatch(
            nodeId: $base->key->nodeId,
            locale: $base->key->locale,
            expectedVersion: $form->expectedVersion,
            schemaRef: $form->schemaRef,
            operationKey: $operationKey !== '' ? $operationKey : 'op-'.bin2hex(random_bytes(8)),
            operations: $operations,
            baseRevision: $base->baseRevision,
        );
    }

    /**
     * Applies a DraftPatch onto a server DraftDocument by placement ID, preserving untouched server-known fields.
     *
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $sharedSections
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
            return $base->withBody($this->applySectionOperations($base->body, $patch->operations));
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

        if ($base->body instanceof GlobalBody) {
            $values = $base->body->values;
            foreach ($patch->operations as $op) {
                $kind = $op['op'] ?? '';
                if ($kind === 'set_global_values' && is_array($op['values'] ?? null)) {
                    foreach ($op['values'] as $k => $v) {
                        $values[(string) $k] = $v;
                    }
                } elseif ($kind === 'set_field' && is_string($op['field'] ?? null) && $op['field'] !== '') {
                    $values[$op['field']] = $op['value'] ?? null;
                } elseif ($kind === 'unset_field' && is_string($op['field'] ?? null) && $op['field'] !== '') {
                    unset($values[$op['field']]);
                } else {
                    throw new ContentException('invalid_operation', 422, 'Unsupported operation for global document.');
                }
            }

            return $base->withBody(new GlobalBody(
                values: $values,
                handle: $base->body->handle,
                blueprintKey: $base->body->blueprintKey,
            ));
        }

        $pageBody = $base->body;
        $slots = $pageBody->slots;
        foreach ($patch->operations as $op) {
            $this->slotDiffEngine->applyPageOperation($pageBody, $slots, $op, $locked, $sections);
        }

        return $base->withBody($pageBody->withSlots($slots));
    }

    /**
     * Browser IDs name operations in this request only. Allocate permanent IDs under
     * SaveDraft's locks, after its replay check, then use the ordinary operation path.
     *
     * @param  array<string, array<string, mixed>>  $locked
     * @param  array<string, array<string, mixed>>  $sections
     */
    public function applyExternalPatch(DraftDocument $base, DraftPatch $patch, array $locked = [], array $sections = []): DraftDocument
    {
        return $this->slotDiffEngine->applyExternalPatch(
            $base,
            $patch,
            fn (DraftDocument $doc, DraftPatch $opPatch, array $l, array $s): DraftDocument => $this->applyPatch($doc, $opPatch, $l, $s),
            $locked,
            $sections,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $baseValues
     */
    private function diffSectionValues(array &$operations, array $submittedValues, array $baseValues): void
    {
        $allowed = $this->normalizer->collectAllowedSectionFields();
        foreach ($submittedValues as $fieldId => $submitted) {
            if ($fieldId !== 'preset' && ! array_key_exists($fieldId, $allowed)) {
                throw new ContentException('unknown_field', 422, "Unknown section field '{$fieldId}'.", [['field' => $fieldId, 'code' => 'unknown_field']]);
            }
            if (is_array($submitted) && ($submitted['mode'] ?? null) === 'reset') {
                if (array_key_exists($fieldId, $baseValues)) {
                    $operations[] = ['op' => 'unset_section_field', 'fieldId' => $fieldId];
                }

                continue;
            }
            $val = (is_array($submitted) && array_key_exists('mode', $submitted) && array_key_exists('value', $submitted))
                ? $submitted['value']
                : $submitted;
            if (! array_key_exists($fieldId, $baseValues) || $baseValues[$fieldId] !== $val) {
                $operations[] = ['op' => 'set_section_field', 'fieldId' => $fieldId, 'value' => $val];
            }
        }
    }

    /** @param list<array<string, mixed>> $operations */
    private function applySectionOperations(SectionBody $body, array $operations): SectionBody
    {
        $values = $body->values;
        $allowed = $this->normalizer->collectAllowedSectionFields();
        foreach ($operations as $op) {
            $opKind = (string) ($op['op'] ?? '');
            if ($opKind === 'set_section_field') {
                $fieldId = $op['fieldId'] ?? null;
                if (! is_string($fieldId) || ($fieldId !== 'preset' && ! array_key_exists($fieldId, $allowed))) {
                    throw new ContentException('unknown_field', 422, "Unknown section field '{$fieldId}'.", [['field' => (string) $fieldId, 'code' => 'unknown_field']]);
                }
                if (! array_key_exists('value', $op)) {
                    throw new ContentException('invalid_operation', 422, 'set_section_field requires value.');
                }
                $values[$fieldId] = $op['value'];
            } elseif ($opKind === 'unset_section_field') {
                $fieldId = $op['fieldId'] ?? null;
                if (! is_string($fieldId) || ($fieldId !== 'preset' && ! array_key_exists($fieldId, $allowed))) {
                    throw new ContentException('unknown_field', 422, "Unknown section field '{$fieldId}'.", [['field' => (string) $fieldId, 'code' => 'unknown_field']]);
                }
                unset($values[$fieldId]);
            } elseif ($opKind === 'set_section_values' && is_array($op['values'] ?? null)) {
                foreach ($op['values'] as $fieldId => $val) {
                    if (! is_string($fieldId) || ($fieldId !== 'preset' && ! array_key_exists($fieldId, $allowed))) {
                        throw new ContentException('unknown_field', 422, "Unknown section field '{$fieldId}'.", [['field' => (string) $fieldId, 'code' => 'unknown_field']]);
                    }
                    $values[$fieldId] = $val;
                }
            } else {
                throw new ContentException('invalid_operation', 422, 'Unsupported operation for section document.');
            }
        }

        return new SectionBody($values);
    }
}
