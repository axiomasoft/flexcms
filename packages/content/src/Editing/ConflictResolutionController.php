<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Data\EditorContext;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\EffectiveValues;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\SaveDraft;

/**
 * Coordinates three-way draft conflict detection, review comparisons, field choice selection,
 * and lock-verified conflict resolution commits for EditPage.
 */
final readonly class ConflictResolutionController
{
    public function __construct(
        private EditorSessionController $session,
        private ContentAuthorizer $authorizer,
        private DocumentRows $rows,
        private PageDraftMapper $mapper,
        private SaveDraft $saveDraft,
        private SharedSectionImpactController $impactController,
        private ImpactPreview $impactPreview,
        private SharedSections $shared,
    ) {}

    public function openConflict(EditPage $page, EditorContext $context, DraftPatch $intent): void
    {
        $scope = $context->scope;
        $viewer = $context->viewer;
        $this->authorizer->assertAllowed($scope, $viewer, 'preview', $page->nodeId);
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }
        // SaveDraft checks CAS before applying metadata. The review screen has no editable fields.
        foreach ($intent->operations as $operation) {
            if ($operation['op'] === 'set_page_metadata') {
                (new PageMetadataInput)->validate(array_diff_key($operation, ['op' => true]));
            }
        }
        $original = $this->session->originalDraft($page, $scope);
        $base = $this->mapper->toForm(
            $scope,
            $viewer,
            $original,
            $page->form->visibleFieldsByBlock,
            $page->form->hiddenInstances,
            $page->sharedSections,
            $page->lockedValuesByInstance,
        );
        $fields = DraftConflict::changes($base, $intent);
        $page->conflictDetails = [
            'code' => 'stale_draft',
            'from' => $original->version,
            'schema' => $intent->schemaRef,
            'fields' => $fields,
            'choices' => [],
            'plan' => null,
        ];
        $page->form = null;
        $page->draftBase = '';
        $page->sharedSections = $page->baselineSectionValues = $page->selectionChoices = [];
        $page->activePreview = $page->selectedTarget = $page->selectedEdit = null;
        $page->selectionValue = '';
        $page->impactSummary = $page->confirmedScopePayload = null;
        $page->scopeConfirmed = false;
        $page->lastReceipt = null;
        $this->refreshComparison($page, $context);
    }

    public function assertConflictAccess(EditPage $page, EditorContext $context): void
    {
        $scope = $context->scope;
        $viewer = $context->viewer;
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
        $this->authorizer->assertAllowed($scope, $viewer, 'preview', $page->nodeId);
        $this->authorizer->assertAllowed($scope, $viewer, 'read', $page->nodeId);
        $this->session->assertBinding($page, $scope, $principal);
        if (! isset($page->conflictDetails['fields']) || ! is_array($page->conflictDetails['fields'])) {
            throw new ContentException('confirmation_required', 409, 'Сначала сравните версии.');
        }
        foreach ($page->conflictDetails['fields'] as $row) {
            if (! is_array($row) || ! is_array($row['op'] ?? null)) {
                continue;
            }
            $action = ($row['op']['op'] ?? '') === 'set_section_field' ? 'section_write' : 'write';
            $fieldId = is_string($row['fieldId'] ?? null) ? $row['fieldId'] : null;
            $this->authorizer->assertAllowed($scope, $viewer, 'read', $page->nodeId, $fieldId);
            $this->authorizer->assertAllowed($scope, $viewer, $action, $page->nodeId, $fieldId);
        }
    }

    public function chooseConflict(EditPage $page, EditorContext $context, int $index, string $choice): void
    {
        if ($this->refreshComparison($page, $context)) {
            return;
        }
        if (! isset($page->conflictDetails['fields'][$index]) || ! in_array($choice, ['mine', 'current'], true)) {
            throw new ContentException('invalid_input', 422, 'Выберите один из вариантов поля.');
        }
        $details = $page->conflictDetails;
        /** @var array<int, string> $choices */
        $choices = is_array($details['choices'] ?? null) ? $details['choices'] : [];
        $choices[$index] = $choice;
        $details['choices'] = $choices;
        $details['plan'] = null;
        $page->conflictDetails = $details;
        if (count($choices) === count($details['fields'])) {
            $key = 'resolve-'.bin2hex(random_bytes(16));
            $patch = $this->chosenPatch($page, $key);
            $details['plan'] = [
                'key' => $key,
                'impact' => $this->conflictImpact($page, $context, $patch),
            ];
            $page->conflictDetails = $details;
        }
    }

    public function confirmConflict(EditPage $page, EditorContext $context, string $reviewKey): void
    {
        $this->assertConflictAccess($page, $context);
        $plan = $page->conflictDetails['plan'] ?? null;
        if (! is_array($plan) || ! is_string($plan['key'] ?? null) || ! hash_equals($plan['key'], $reviewKey)) {
            throw new ContentException('confirmation_required', 409, 'Сначала выберите варианты полей.');
        }
        $patch = $this->chosenPatch($page, $reviewKey);
        try {
            $receipt = $this->rows->db()->transaction(
                fn (): ?DraftReceipt => $this->commitReviewedPatch($page, $context, $patch, $plan['impact']),
            );
        } catch (ContentException $e) {
            if ($e->errorCode !== 'impact_changed') {
                throw $e;
            }
            $this->invalidateChoices($page);

            return;
        }

        $this->session->remountKeepingSlotEdits($page);
        $page->lastReceipt = $receipt;
        $page->status = match (true) {
            $page->hasUnsavedChanges => 'changed',
            $receipt === null => 'loaded',
            default => 'accepted',
        };
    }

    /** @param list<array<string, mixed>> $reviewedImpact */
    private function commitReviewedPatch(EditPage $page, EditorContext $context, DraftPatch $patch, array $reviewedImpact): ?DraftReceipt
    {
        $this->assertConflictAccess($page, $context);
        $scope = $context->scope;
        if (($patch->operations[0]['op'] ?? null) === 'set_section_field') {
            $this->rows->lockSharedSectionImpact(includeRevisions: true);
        }
        $this->rows->lockNode($scope, $page->nodeId, $page->mountedDocumentId);
        $row = $this->rows->lockDraft($scope, new DocumentKey($scope, $page->nodeId, $page->locale));
        /** @var array<string, mixed> $deps */
        $deps = is_array($page->conflictDetails['dependencies'] ?? null) ? $page->conflictDetails['dependencies'] : [];
        $sections = array_keys($deps);
        sort($sections, SORT_STRING);
        foreach ($sections as $id) {
            $this->rows->lockNode($scope, $id);
        }

        // Recheck after waiting for locks. SaveDraft verifies the author and input hash on a retry.
        $this->assertConflictAccess($page, $context);
        $draft = $row['document'] ?? throw new ContentException('hidden', 404, "Draft '{$page->nodeId}' not found.");
        $fresh = $this->comparison($page, $context, $draft);
        if ($row['operation_key'] !== $patch->operationKey) {
            $changed = $this->applyComparison($page, $fresh);
            if ($changed || $reviewedImpact !== $this->conflictImpact($page, $context, $patch, $draft)) {
                throw new ContentException('impact_changed', 409, 'Область изменения устарела.');
            }
        }
        if ($patch->isEmpty()) {
            return null;
        }

        return $this->saveDraft->handle(
            $scope,
            $context->viewer,
            $patch,
            values: new EffectiveValues(
                locked: $page->lockedValuesByInstance,
                themeDefaults: $page->themeDefaultsByBlock,
            ),
        );
    }

    public function refreshBeforeRender(EditPage $page, EditorContext $context): void
    {
        $this->refreshComparison($page, $context);
        $plan = $page->conflictDetails['plan'] ?? null;
        if (is_array($plan) && is_string($plan['key'] ?? null)) {
            $patch = $this->chosenPatch($page, $plan['key']);
            if ($plan['impact'] !== $this->conflictImpact($page, $context, $patch)) {
                $this->invalidateChoices($page);
            }
        }
    }

    private function refreshComparison(EditPage $page, EditorContext $context): bool
    {
        $this->assertConflictAccess($page, $context);
        $draft = $this->session->loadServerDraft($page, $context->scope);

        return $this->applyComparison($page, $this->comparison($page, $context, $draft));
    }

    /** @return array<string, mixed> */
    private function comparison(EditPage $page, EditorContext $context, DraftDocument $draft): array
    {
        $scope = $context->scope;
        $viewer = $context->viewer;
        $sections = $this->shared->all($scope, $viewer, $page->locale);
        $current = $this->mapper->toForm($scope, $viewer, $draft, sharedSectionsOverride: $sections, lockedOverride: $page->lockedValuesByInstance);
        $details = $page->conflictDetails ?? [];
        if ($current->schemaRef !== ($details['schema'] ?? null)) {
            throw new ContentException('field_unavailable', 409, 'Схема полей изменилась.');
        }
        $fields = is_array($page->conflictDetails['fields'] ?? null) ? $page->conflictDetails['fields'] : [];
        $dependencies = [];
        foreach ($fields as &$row) {
            if (! is_array($row)) {
                continue;
            }
            $now = DraftConflict::read($current, $row);
            $baseRow = is_array($row['base'] ?? null) ? $row['base'] : [];
            if (($now['binding'] ?? null) !== ($baseRow['binding'] ?? null)) {
                throw new ContentException('field_unavailable', 409, 'Привязка поля изменилась.');
            }
            $row['current'] = $now;
            $row['overlap'] = $baseRow !== $now;
            $id = is_string($now['binding'][2] ?? null) ? $now['binding'][2] : null;
            while ($id !== null && ! isset($dependencies[$id])) {
                $this->authorizer->assertAllowed($scope, $viewer, 'read', $id);
                $key = new DocumentKey($scope, $id, $page->locale);
                $active = $this->rows->readDraft($scope, $key);
                $dependencies[$id] = [$sections[$id]['version'] ?? null, $active?->version];
                $nextId = $sections[$id]['values']['preset'] ?? null;
                $id = is_string($nextId) ? $nextId : null;
            }
        }
        unset($row);

        return ['fields' => $fields, 'version' => $draft->version, 'revision' => $draft->baseRevision, 'dependencies' => $dependencies];
    }

    /** @param array<string, mixed> $fresh */
    private function applyComparison(EditPage $page, array $fresh): bool
    {
        $details = $page->conflictDetails ?? [];
        if (($details['fields'] ?? null) === $fresh['fields']
            && ($details['version'] ?? null) === $fresh['version']
            && ($details['revision'] ?? null) === $fresh['revision']
            && ($details['dependencies'] ?? null) === $fresh['dependencies']) {
            return false;
        }
        $changed = isset($details['version']);
        $page->conflictDetails = array_replace($details, $fresh);
        if ($changed) {
            $this->invalidateChoices($page);
        }

        return true;
    }

    private function invalidateChoices(EditPage $page): void
    {
        $details = $page->conflictDetails ?? [];
        $details['code'] = 'impact_changed';
        $details['choices'] = [];
        $details['plan'] = null;
        $page->conflictDetails = $details;
    }

    private function chosenPatch(EditPage $page, string $key): DraftPatch
    {
        $review = $page->conflictDetails ?? [];
        /** @var list<array<string, mixed>> $fields */
        $fields = is_array($review['fields'] ?? null) ? $review['fields'] : [];
        $choices = is_array($review['choices'] ?? null) ? $review['choices'] : [];
        /** @var list<array<string, mixed>> $operations */
        $operations = [];
        foreach ($fields as $index => $row) {
            $choice = $choices[$index] ?? null;
            if ($choice === 'mine') {
                /** @var array<string, mixed> $op */
                $op = is_array($row['op'] ?? null) ? $row['op'] : [];
                $operations[] = $op;
            } elseif ($choice !== 'current') {
                throw new ContentException('confirmation_required', 409, 'Выберите вариант каждого поля.');
            }
        }
        $version = is_int($review['version'] ?? null) ? $review['version'] : 0;
        $schema = is_string($review['schema'] ?? null) ? $review['schema'] : '';
        $revision = is_int($review['revision'] ?? null) ? $review['revision'] : null;

        return new DraftPatch($page->nodeId, $page->locale, $version, $schema, $key, $operations, $revision);
    }

    /** @return list<array<string, mixed>> */
    private function conflictImpact(
        EditPage $page,
        EditorContext $context,
        DraftPatch $patch,
        ?DraftDocument $locked = null,
    ): array {
        $scope = $context->scope;
        $viewer = $context->viewer;
        $draft = $locked ?? $this->session->loadServerDraft($page, $scope);
        if ($draft->version !== $patch->expectedVersion) {
            throw new ContentException('impact_changed', 409, 'Версия изменилась.');
        }
        $after = $this->mapper->applyPatch($draft, $patch, $page->lockedValuesByInstance);
        $impact = [];
        foreach ($patch->operations as $op) {
            if ($draft->body instanceof SectionBody && $after->body instanceof SectionBody) {
                $field = is_string($op['fieldId'] ?? null) ? $op['fieldId'] : '';
                $summary = $this->impactController->sharedImpact(
                    $page,
                    $scope,
                    $viewer,
                    $this->authorizer,
                    $this->rows,
                    $this->impactPreview,
                    $page->nodeId,
                    $field,
                    $draft->body->values,
                    $after->body->values,
                );
                $placements = [];
                foreach ($summary['affectedPlacements'] as $placement) {
                    $this->authorizer->assertAllowed($scope, $viewer, 'read', $placement['nodeId'], $field);
                    $placements[] = array_intersect_key($placement, array_flip(['nodeId', 'instanceChain', 'changed']));
                }
                $impact[] = [
                    'summary' => $field.' · '.$summary['summary'],
                    'placements' => $placements,
                    'digest' => hash('sha256', json_encode($this->impactController->comparableImpact($summary), JSON_THROW_ON_ERROR)),
                ];
            } else {
                $field = DraftConflict::fieldId($op);
                $impact[] = ['summary' => 'Только на этой странице · '.($op['instance'] ?? $page->nodeId).'.'.$field, 'placements' => []];
            }
        }

        return $impact;
    }
}
