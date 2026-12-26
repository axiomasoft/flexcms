<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates block tree mutations (add/copy/move/remove/detach/createSharedSection/variant/link/field edits)
 * on behalf of EditPage without holding Livewire state.
 */
final class BlockTreeController
{
    /** @return ?array<string, mixed> */
    public function setLocalField(EditPage $page, string $instance, string $fieldId, mixed $value, string $mode = 'local'): ?array
    {
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }

        $spec = FieldValueNormalizer::findFieldSpec($page->form->slots, $instance, $fieldId);
        $normalizedValue = FieldValueNormalizer::normalizeUiValue($spec, $value, $mode);

        if ($page->status === 'submitting' || $page->status === 'unknown') {
            $page->hasUnsavedChanges = true;

            return [
                'kind' => 'set_field',
                'instance' => $instance,
                'fieldId' => $fieldId,
                'value' => $normalizedValue,
                'mode' => $mode,
            ];
        }

        $this->applyLocalFieldToForm($page, $instance, $fieldId, $normalizedValue, $mode);
        $page->focusInstance = $instance;
        $page->focusFieldId = $fieldId;
        $page->focusControl = "field:{$instance}:{$fieldId}";
        $page->status = 'changed';
        $page->hasUnsavedChanges = true;

        return null;
    }

    public function applyLocalFieldToForm(EditPage $page, string $instance, string $fieldId, mixed $value, string $mode): void
    {
        if (! $page->form instanceof FormState) {
            return;
        }
        $slots = $page->form->slots;
        $found = false;
        $edit = function (array &$current) use (&$edit, &$found, $instance, $fieldId, $value, $mode): void {
            foreach ($current as &$items) {
                if (! is_array($items)) {
                    continue;
                }
                foreach ($items as &$item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    if (($item['instance'] ?? null) === $instance) {
                        /** @var array<string, mixed> $fields */
                        $fields = is_array($item['fields'] ?? null) ? $item['fields'] : [];
                        $existingField = is_array($fields[$fieldId] ?? null) ? $fields[$fieldId] : [];
                        $existingOrigin = is_array($existingField['origin'] ?? null) ? $existingField['origin'] : [];
                        $fields[$fieldId] = array_replace($existingField, [
                            'mode' => $mode,
                            'value' => in_array($mode, ['explicit_null', 'reset'], true) ? null : $value,
                            'dirty' => true,
                            'origin' => $existingOrigin,
                        ]);
                        $item['fields'] = $fields;
                        $found = true;

                        return;
                    }
                    if (isset($item['slots']) && is_array($item['slots'])) {
                        $childSlots = $item['slots'];
                        $edit($childSlots);
                        $item['slots'] = $childSlots;
                        if ($found) {
                            return;
                        }
                    }
                }
            }
        };
        $edit($slots);

        if (! $found) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found in form.");
        }
        /** @var array<string, list<array<string, mixed>>> $slots */
        $page->form = $page->form->withSlots($slots);
    }

    public function setVariant(EditPage $page, string $slotName, string $instance, ?string $variant): void
    {
        if (! $page->form instanceof FormState || ! isset($page->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $slots = $page->form->slots;
        $found = false;
        foreach ($slots[$slotName] as &$item) {
            if (($item['instance'] ?? null) === $instance) {
                $item['variant'] = $variant === '' ? null : $variant;
                $found = true;
                break;
            }
        }
        unset($item);

        if (! $found) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found in '{$slotName}'.");
        }

        $page->form = $page->form->withSlots($slots);
        $page->focusInstance = $instance;
        $page->focusFieldId = 'variant';
        $page->focusControl = "variant:{$instance}";
        $page->status = 'changed';
        $page->hasUnsavedChanges = true;
    }

    public function addBlock(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        DraftDocument $base,
        string $slotName,
        string $type,
        ?string $sectionId = null,
    ): void {
        $this->assertStructuralEdit($page);
        if (! $page->form instanceof FormState || ! $base->body instanceof PageBody || ! isset($base->body->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, 'Slot is not declared on this page.');
        }
        $palette = app(BlockPalette::class);
        $schema = $palette->schema($type, $slotName);
        $shared = [];
        if ($sectionId !== null) {
            $sections = app(SharedSections::class)->require($scope, $viewer, $page->locale, $sectionId);
            $shared = $sections[$sectionId]['values'];
            if (! $palette->compatible($schema, $shared)) {
                throw new ContentException('incompatible_section', 422, 'Section is incompatible with this block.');
            }
        }
        $slots = $page->form->slots;
        $instance = 'pending-'.bin2hex(random_bytes(8));
        $slots[$slotName][] = [
            'action' => 'add',
            'instance' => $instance,
            'type' => $type,
            'variant' => null,
            'preset' => $sectionId,
            'fields' => $palette->fields($schema, $shared),
            'slots' => [],
        ];
        $page->form = $page->form->withSlots($slots);
        $page->focusInstance = $instance;
        $page->focusControl = 'block:'.$instance;
        $page->status = 'changed';
        $page->hasUnsavedChanges = true;
    }

    public function setLinkField(EditPage $page, string $instance, string $fieldId, string $part, string $value): void
    {
        foreach ($page->form->slots ?? [] as $items) {
            foreach ($items as $item) {
                if ($item['instance'] === $instance) {
                    $schema = app(BlockRegistry::class)->require($item['type']);
                    if (($schema->fields[$fieldId]['type'] ?? '') !== 'link' || ! in_array($part, ['label', 'href', 'nodeId'], true)) {
                        throw new ContentException('unknown_field', 422, 'Unknown link field.');
                    }
                    $link = is_array($item['fields'][$fieldId]['value']) ? $item['fields'][$fieldId]['value'] : [];
                    if ($part === 'href') {
                        unset($link['nodeId'], $link['targetNodeId']);
                    }
                    if ($part === 'nodeId') {
                        unset($link['href'], $link['targetNodeId']);
                    }
                    $link[$part] = $value;
                    $this->setLocalField($page, $instance, $fieldId, $link);

                    return;
                }
            }
        }
        throw new ContentException('unknown_instance', 422, 'Placement not found.');
    }

    public function detachBlock(EditPage $page, string $slotName, string $instance): void
    {
        $this->assertStructuralEdit($page);
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }
        $slots = $page->form->slots;
        foreach ($slots[$slotName] ?? [] as $index => $item) {
            if ($item['instance'] === $instance && $item['preset'] !== null) {
                $slots[$slotName][$index]['action'] = 'detach';
                $slots[$slotName][$index]['expectedSectionVersion'] = $item['sectionVersion'] ?? null;
                $page->form = $page->form->withSlots($slots);
                $page->status = 'changed';
                $page->hasUnsavedChanges = true;

                return;
            }
        }
        throw new ContentException('not_linked_section', 422, 'Select a saved shared placement.');
    }

    public function createSharedSection(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        SaveDraft $saveDraft,
        DraftDocument $draft,
        string $slotName,
        string $instance,
    ): void {
        $this->assertStructuralEdit($page);
        if ($page->hasUnsavedChanges) {
            throw new ContentException('unsaved_changes', 422, 'Save the page before creating a section.');
        }
        DB::transaction(fn () => app(WorkScopeRunner::class)->run(
            app(SiteDataContext::class)->current(),
            function () use ($page, $scope, $viewer, $authorizer, $rows, $mapper, $saveDraft, $draft, $slotName, $instance): void {
                $authorizer->assertAllowed($scope, $viewer, 'section_write', $page->nodeId);
                $sections = app(SharedSections::class)->all($scope, $viewer, $page->locale);
                $serverForm = $mapper->toForm($scope, $viewer, $draft, sharedSectionsOverride: $sections);
                foreach ($serverForm->slots[$slotName] ?? [] as $item) {
                    if ($item['instance'] !== $instance) {
                        continue;
                    }
                    /** @var array<string, mixed> $values */
                    $values = [];
                    $schema = app(BlockPalette::class)->schema($item['type'], $slotName);
                    foreach ($item['fields'] as $field => $data) {
                        $spec = $schema['fields'][$field];
                        if (in_array('shared', $spec['allowedLayers'] ?? ['shared'], true) && FieldSchemaValidator::accepts($spec, $data['value'])) {
                            $values[(string) $field] = $data['value'];
                        }
                    }
                    if ($values === []) {
                        throw new ContentException('incompatible_section', 422, 'Block has no shareable fields.');
                    }
                    $id = 'section-'.bin2hex(random_bytes(16));
                    $rows->createNode($scope, $id, NodeKind::Section);
                    $initial = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($scope, $id, $page->locale), 0, null, new SectionBody($values));
                    $saveDraft->handle(
                        $scope,
                        $viewer,
                        new DraftPatch($id, $page->locale, 0, $serverForm->schemaRef, 'create-'.$id, []),
                        $initial,
                    );
                    $page->announcements[] = 'Создана общая секция '.$id;

                    return;
                }
                throw new ContentException('unknown_instance', 422, 'Saved placement not found.');
            },
        ));
    }

    public function copyBlock(EditPage $page, DraftDocument $draft, string $slotName, string $instance): void
    {
        if (! $page->form instanceof FormState || ! isset($page->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $items = $page->form->slots[$slotName];
        $idx = $this->findIndex($items, $slotName, $instance);
        if (in_array($items[$idx]['action'] ?? 'keep', ['add', 'copy'], true)) {
            throw new ContentException('unsaved_source', 422, 'Сохраните блок перед копированием.');
        }

        if (! $draft->body instanceof PageBody || ! self::slotsContainInstance($draft->body->slots, $instance)) {
            throw new ContentException('unsaved_source', 422, 'Сохраните блок перед копированием.');
        }

        array_splice($items, $idx + 1, 0, [[
            'action' => 'copy',
            'sourceInstance' => $instance,
            'instance' => 'pending-copy-'.bin2hex(random_bytes(8)),
            'type' => (string) ($items[$idx]['type'] ?? ''),
            'fields' => [],
            'slots' => [],
        ]]);

        $slots = $page->form->slots;
        $slots[$slotName] = $items;
        $page->form = $page->form->withSlots($slots);
        $page->focusInstance = $instance;
        $page->focusFieldId = null;
        $page->focusControl = "block:{$instance}";
        $page->announcements[] = sprintf('Создана копия блока %s', $instance);
        $page->status = 'changed';
        $page->hasUnsavedChanges = true;
    }

    public function moveBlock(EditPage $page, string $slotName, string $instance, int $delta): void
    {
        if (! $page->form instanceof FormState || ! isset($page->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $items = $page->form->slots[$slotName];
        $idx = $this->findIndex($items, $slotName, $instance);
        $targetIdx = $idx + $delta;
        if ($targetIdx < 0 || $targetIdx >= count($items)) {
            return;
        }

        $moved = $items[$idx];
        array_splice($items, $idx, 1);
        array_splice($items, $targetIdx, 0, [$moved]);

        $slots = $page->form->slots;
        $slots[$slotName] = $items;
        $page->form = $page->form->withSlots($slots);
        $page->focusInstance = $instance;
        $page->focusFieldId = null;
        $page->focusControl = "block:{$instance}";
        $page->announcements[] = sprintf('Блок %s перемещён на позицию %d из %d', $instance, $targetIdx + 1, count($items));
        $page->status = 'changed';
        $page->hasUnsavedChanges = true;
    }

    public function removeBlock(EditPage $page, string $slotName, string $instance): void
    {
        if (! $page->form instanceof FormState || ! isset($page->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $items = $page->form->slots[$slotName];
        $idx = $this->findIndex($items, $slotName, $instance);
        if (in_array($items[$idx]['action'] ?? 'keep', ['add', 'copy'], true)) {
            array_splice($items, $idx, 1);
        } else {
            $items[$idx]['action'] = 'delete';
        }

        $slots = $page->form->slots;
        $slots[$slotName] = $items;
        $page->form = $page->form->withSlots($slots);

        $remaining = array_values(array_filter(
            $items,
            static fn (array $it): bool => ($it['action'] ?? 'keep') !== 'delete',
        ));
        if ($remaining === []) {
            $page->focusInstance = null;
            $page->focusFieldId = null;
            $page->focusControl = 'add-block';
        } else {
            $neighbor = $remaining[min($idx, count($remaining) - 1)];
            $page->focusInstance = (string) $neighbor['instance'];
            $page->focusFieldId = null;
            $page->focusControl = 'block:'.$page->focusInstance;
        }

        $page->status = 'changed';
        $page->hasUnsavedChanges = true;
    }

    public function formContainsInstance(EditPage $page, string $instance): bool
    {
        if (! $page->form instanceof FormState) {
            return false;
        }
        $contains = static function (array $slots) use (&$contains, $instance): bool {
            foreach ($slots as $items) {
                if (! is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    if (($item['instance'] ?? null) === $instance || (is_array($item['slots'] ?? null) && $contains($item['slots']))) {
                        return true;
                    }
                }
            }

            return false;
        };

        return $contains($page->form->slots);
    }

    public function setInitialFocus(EditPage $page): void
    {
        if (! $page->form instanceof FormState) {
            return;
        }
        if ($page->form->kind === NodeKind::Section && $page->form->sectionValues !== []) {
            $firstField = array_key_first($page->form->sectionValues);
            $page->focusInstance = null;
            $page->focusFieldId = $firstField;
            $page->focusControl = "section:{$page->nodeId}:{$firstField}";

            return;
        }
        foreach ($page->form->slots as $items) {
            if ($items !== []) {
                $page->focusInstance = (string) $items[0]['instance'];
                $page->focusFieldId = null;
                $page->focusControl = 'block:'.$page->focusInstance;

                return;
            }
        }
        $page->focusInstance = null;
        $page->focusFieldId = null;
        $page->focusControl = 'add-block';
    }

    /** @param array<string, Slot> $slots */
    private static function slotsContainInstance(array $slots, string $instance): bool
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if ($placement->instance === $instance || self::slotsContainInstance($placement->slots, $instance)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function assertStructuralEdit(EditPage $page): void
    {
        if (! $page->form instanceof FormState || in_array($page->status, ['submitting', 'unknown'], true)) {
            throw new ContentException('save_in_progress', 409, 'Wait for the current save.');
        }
    }

    /** @param list<array<string, mixed>> $items */
    private function findIndex(array $items, string $slotName, string $instance): int
    {
        foreach ($items as $i => $item) {
            if (($item['instance'] ?? null) === $instance) {
                return $i;
            }
        }
        throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found in '{$slotName}'.");
    }
}
