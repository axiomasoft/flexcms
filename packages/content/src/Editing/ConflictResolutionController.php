<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates three-way draft conflict detection, review comparisons, field choice selection,
 * and lock-verified conflict resolution commits for EditPage.
 */
final class ConflictResolutionController
{
    public function __construct(
        private readonly SharedSectionImpactController $impactController = new SharedSectionImpactController,
    ) {}

    /**
     * @param  callable(SiteScope): DraftDocument  $loadDraft
     * @param  callable(SiteScope, SiteUser): string  $bindingOf
     * @param  array<string, array<string, mixed>>  $originalSections
     */
    public function openConflict(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        DraftDocument $original,
        callable $loadDraft,
        callable $bindingOf,
        array $originalSections,
        DraftPatch $intent,
    ): void {
        $authorizer->assertAllowed($scope, $viewer, 'preview', $page->nodeId);
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }
        $base = $mapper->toForm(
            $scope,
            $viewer,
            $original,
            $page->form->visibleFieldsByBlock,
            $page->form->hiddenInstances,
            $originalSections,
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
        $this->refreshComparison($page, $this->comparison($page, $scope, $viewer, $authorizer, $rows, $mapper, $loadDraft, $bindingOf));
    }

    /** @param callable(SiteScope, SiteUser): string $bindingOf */
    public function assertConflictAccess(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        callable $bindingOf,
    ): void {
        $principal = $authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
        $authorizer->assertAllowed($scope, $viewer, 'preview', $page->nodeId);
        $authorizer->assertAllowed($scope, $viewer, 'read', $page->nodeId);
        if ($page->editorBinding !== $bindingOf($scope, $principal)) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }
        if (! isset($page->conflictDetails['fields']) || ! is_array($page->conflictDetails['fields'])) {
            throw new ContentException('confirmation_required', 409, 'Сначала сравните версии.');
        }
        foreach ($page->conflictDetails['fields'] as $row) {
            if (! is_array($row) || ! is_array($row['op'] ?? null)) {
                continue;
            }
            $action = ($row['op']['op'] ?? '') === 'set_section_field' ? 'section_write' : 'write';
            $fieldId = is_string($row['fieldId'] ?? null) ? $row['fieldId'] : null;
            $authorizer->assertAllowed($scope, $viewer, 'read', $page->nodeId, $fieldId);
            $authorizer->assertAllowed($scope, $viewer, $action, $page->nodeId, $fieldId);
        }
    }

    /**
     * @param  callable(SiteScope): DraftDocument  $loadDraft
     * @param  callable(SiteScope, SiteUser): string  $bindingOf
     */
    public function chooseConflict(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        ImpactPreview $impactPreview,
        callable $loadDraft,
        callable $bindingOf,
        int $index,
        string $choice,
    ): void {
        if ($this->refreshComparison($page, $this->comparison($page, $scope, $viewer, $authorizer, $rows, $mapper, $loadDraft, $bindingOf))) {
            return;
        }
        if ($page->conflictDetails === null || ! is_array($page->conflictDetails['fields'] ?? null) || ! isset($page->conflictDetails['fields'][$index]) || ! in_array($choice, ['mine', 'current'], true)) {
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
                'impact' => $this->conflictImpact($page, $scope, $viewer, $authorizer, $rows, $mapper, $impactPreview, $loadDraft, $patch),
            ];
            $page->conflictDetails = $details;
        }
    }

    /**
     * @param  callable(SiteScope): DraftDocument  $loadDraft
     * @param  callable(SiteScope, SiteUser): string  $bindingOf
     */
    public function confirmConflict(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        SaveDraft $saveDraft,
        ImpactPreview $impactPreview,
        callable $loadDraft,
        callable $bindingOf,
        string $reviewKey,
    ): void {
        $this->assertConflictAccess($page, $scope, $viewer, $authorizer, $bindingOf);
        $plan = is_array($page->conflictDetails['plan'] ?? null) ? $page->conflictDetails['plan'] : null;
        if ($plan === null || ! is_string($plan['key'] ?? null) || ! hash_equals($plan['key'], $reviewKey)) {
            throw new ContentException('confirmation_required', 409, 'Сначала выберите варианты полей.');
        }
        $patch = $this->chosenPatch($page, $plan['key']);
        try {
            $receipt = DB::transaction(fn () => app(WorkScopeRunner::class)->run(
                app(SiteDataContext::class)->current(),
                function () use ($page, $scope, $viewer, $authorizer, $rows, $mapper, $saveDraft, $impactPreview, $loadDraft, $bindingOf, $patch, $plan): ?DraftReceipt {
                    $this->assertConflictAccess($page, $scope, $viewer, $authorizer, $bindingOf);
                    if (($patch->operations[0]['op'] ?? null) === 'set_section_field') {
                        DB::statement('LOCK TABLE cms_documents, cms_document_variants, cms_drafts, cms_revisions IN SHARE ROW EXCLUSIVE MODE');
                    }
                    $rows->lockNode($scope, $page->nodeId);
                    $row = $rows->lockDraft($scope, new DocumentKey($scope, $page->nodeId, $page->locale));
                    /** @var array<string, mixed> $deps */
                    $deps = is_array($page->conflictDetails['dependencies'] ?? null) ? $page->conflictDetails['dependencies'] : [];
                    $sections = array_keys($deps);
                    sort($sections, SORT_STRING);
                    foreach ($sections as $id) {
                        $rows->lockNode($scope, $id);
                    }
                    $fresh = $this->comparison($page, $scope, $viewer, $authorizer, $rows, $mapper, $loadDraft, $bindingOf);
                    if (($row['operation_key'] ?? null) !== $patch->operationKey) {
                        if ($this->refreshComparison($page, $fresh)
                            || $plan['impact'] !== $this->conflictImpact($page, $scope, $viewer, $authorizer, $rows, $mapper, $impactPreview, $loadDraft, $patch)) {
                            throw new ContentException('impact_changed', 409, 'Область изменения устарела.');
                        }
                    }
                    if ($patch->isEmpty()) {
                        return null;
                    }
                    $receipt = $saveDraft->handle(
                        $scope,
                        $viewer,
                        $patch,
                        lockedValuesByInstance: $page->lockedValuesByInstance,
                        themeDefaultsByBlock: $page->themeDefaultsByBlock,
                    );
                    $saved = $loadDraft($scope);
                    if ($saved->version !== $receipt->version) {
                        throw new ContentException('stale_draft', 409, 'Версия сохранённого черновика изменилась.');
                    }

                    return new DraftReceipt(
                        nodeId: $receipt->nodeId,
                        locale: $receipt->locale,
                        version: $receipt->version,
                        baseRevision: $receipt->baseRevision,
                        operationKey: $receipt->operationKey,
                        inputHash: $receipt->inputHash,
                        documentHash: $saved->canonicalHash(),
                        replayed: $receipt->replayed,
                        references: $receipt->references,
                    );
                },
            ));
        } catch (ContentException $e) {
            if ($e->errorCode !== 'impact_changed') {
                throw $e;
            }
            $this->invalidateChoices($page);

            return;
        }
        $page->mount($page->nodeId, $page->locale);
        $page->lastReceipt = $receipt;
        $page->status = $receipt === null ? 'loaded' : 'accepted';
    }

    /**
     * @param  callable(SiteScope): DraftDocument  $loadDraft
     * @param  callable(SiteScope, SiteUser): string  $bindingOf
     */
    public function refreshBeforeRender(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        ImpactPreview $impactPreview,
        callable $loadDraft,
        callable $bindingOf,
    ): void {
        $this->refreshComparison($page, $this->comparison($page, $scope, $viewer, $authorizer, $rows, $mapper, $loadDraft, $bindingOf));
        $plan = is_array($page->conflictDetails['plan'] ?? null) ? $page->conflictDetails['plan'] : null;
        if ($plan !== null && is_string($plan['key'] ?? null) && $plan['impact'] !== $this->conflictImpact($page, $scope, $viewer, $authorizer, $rows, $mapper, $impactPreview, $loadDraft, $this->chosenPatch($page, $plan['key']))) {
            $this->invalidateChoices($page);
        }
    }

    /**
     * @param  callable(SiteScope): DraftDocument  $loadDraft
     * @param  callable(SiteScope, SiteUser): string  $bindingOf
     * @return array<string, mixed>
     */
    private function comparison(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        callable $loadDraft,
        callable $bindingOf,
    ): array {
        $this->assertConflictAccess($page, $scope, $viewer, $authorizer, $bindingOf);
        $draft = $loadDraft($scope);
        $sections = app(SharedSections::class)->all($scope, $viewer, $page->locale);
        $current = $mapper->toForm($scope, $viewer, $draft, sharedSectionsOverride: $sections, lockedOverride: $page->lockedValuesByInstance);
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
                $authorizer->assertAllowed($scope, $viewer, 'read', $id);
                $key = new DocumentKey($scope, $id, $page->locale);
                $active = $rows->readDraft($scope, $key);
                $dependencies[$id] = [$sections[$id]['version'] ?? null, $active?->version];
                $nextId = $sections[$id]['values']['preset'] ?? null;
                $id = is_string($nextId) ? $nextId : null;
            }
        }
        unset($row);

        return ['fields' => $fields, 'version' => $draft->version, 'revision' => $draft->baseRevision, 'dependencies' => $dependencies];
    }

    /** @param array<string, mixed> $fresh */
    private function refreshComparison(EditPage $page, array $fresh): bool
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

    /**
     * @param  callable(SiteScope): DraftDocument  $loadDraft
     * @return list<array<string, mixed>>
     */
    private function conflictImpact(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        ImpactPreview $impactPreview,
        callable $loadDraft,
        DraftPatch $patch,
    ): array {
        $draft = $loadDraft($scope);
        if ($draft->version !== $patch->expectedVersion) {
            throw new ContentException('impact_changed', 409, 'Версия изменилась.');
        }
        $after = $mapper->applyPatch($draft, $patch, $page->lockedValuesByInstance);
        $impact = [];
        foreach ($patch->operations as $op) {
            if ($draft->body instanceof SectionBody && $after->body instanceof SectionBody) {
                $field = is_string($op['fieldId'] ?? null) ? $op['fieldId'] : '';
                $summary = $this->impactController->sharedImpact(
                    $page,
                    $scope,
                    $viewer,
                    $authorizer,
                    $rows,
                    $impactPreview,
                    $page->nodeId,
                    $field,
                    $draft->body->values,
                    $after->body->values,
                );
                $placements = [];
                foreach ($summary['affectedPlacements'] as $placement) {
                    $authorizer->assertAllowed($scope, $viewer, 'read', $placement['nodeId'], $field);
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
