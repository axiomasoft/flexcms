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

    /** @param array<string, array<string, mixed>> $originalSections */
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
        if (! isset($page->conflictDetails['fields'])) {
            throw new ContentException('confirmation_required', 409, 'Сначала сравните версии.');
        }
        foreach ($page->conflictDetails['fields'] as $row) {
            $action = $row['op']['op'] === 'set_section_field' ? 'section_write' : 'write';
            $authorizer->assertAllowed($scope, $viewer, 'read', $page->nodeId, $row['fieldId']);
            $authorizer->assertAllowed($scope, $viewer, $action, $page->nodeId, $row['fieldId']);
        }
    }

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
        if (! isset($page->conflictDetails['fields'][$index]) || ! in_array($choice, ['mine', 'current'], true)) {
            throw new ContentException('invalid_input', 422, 'Выберите один из вариантов поля.');
        }
        $page->conflictDetails['choices'][$index] = $choice;
        $page->conflictDetails['plan'] = null;
        if (count($page->conflictDetails['choices']) === count($page->conflictDetails['fields'])) {
            $key = 'resolve-'.bin2hex(random_bytes(16));
            $patch = $this->chosenPatch($page, $key);
            $page->conflictDetails['plan'] = [
                'key' => $key,
                'impact' => $this->conflictImpact($page, $scope, $viewer, $authorizer, $rows, $mapper, $impactPreview, $loadDraft, $patch),
            ];
        }
    }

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
        $plan = $page->conflictDetails['plan'];
        if ($plan === null || ! hash_equals($plan['key'], $reviewKey)) {
            throw new ContentException('confirmation_required', 409, 'Сначала выберите варианты полей.');
        }
        $patch = $this->chosenPatch($page, $plan['key']);
        try {
            $receipt = DB::transaction(fn () => app(WorkScopeRunner::class)->run(
                app(SiteDataContext::class)->current(),
                function () use ($page, $scope, $viewer, $authorizer, $rows, $mapper, $saveDraft, $impactPreview, $loadDraft, $bindingOf, $patch, $plan): ?DraftReceipt {
                    $this->assertConflictAccess($page, $scope, $viewer, $authorizer, $bindingOf);
                    if (($patch->operations[0]['op'] ?? null) === 'set_section_field') {
                        DB::statement('LOCK TABLE cms_nodes, cms_drafts, cms_revisions IN SHARE ROW EXCLUSIVE MODE');
                    }
                    $rows->lockNode($scope, $page->nodeId);
                    $row = $rows->lockDraft($scope, new DocumentKey($scope, $page->nodeId, $page->locale));
                    $sections = array_keys($page->conflictDetails['dependencies']);
                    sort($sections, SORT_STRING);
                    foreach ($sections as $id) {
                        $rows->lockNode($scope, (string) $id);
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
        $plan = $page->conflictDetails['plan'];
        if ($plan !== null && $plan['impact'] !== $this->conflictImpact($page, $scope, $viewer, $authorizer, $rows, $mapper, $impactPreview, $loadDraft, $this->chosenPatch($page, $plan['key']))) {
            $this->invalidateChoices($page);
        }
    }

    /** @return array<string, mixed> */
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
        if ($current->schemaRef !== $page->conflictDetails['schema']) {
            throw new ContentException('field_unavailable', 409, 'Схема полей изменилась.');
        }
        $fields = $page->conflictDetails['fields'];
        $dependencies = [];
        foreach ($fields as &$row) {
            $now = DraftConflict::read($current, $row);
            if (($now['binding'] ?? null) !== ($row['base']['binding'] ?? null)) {
                throw new ContentException('field_unavailable', 409, 'Привязка поля изменилась.');
            }
            $row['current'] = $now;
            $row['overlap'] = $row['base'] !== $now;
            $id = $now['binding'][2] ?? null;
            while ($id !== null && ! isset($dependencies[$id])) {
                $authorizer->assertAllowed($scope, $viewer, 'read', $id);
                $key = new DocumentKey($scope, $id, $page->locale);
                $active = $rows->readDraft($scope, $key);
                $dependencies[$id] = [$sections[$id]['version'] ?? null, $active?->version];
                $id = $sections[$id]['values']['preset'] ?? null;
            }
        }
        unset($row);

        return ['fields' => $fields, 'version' => $draft->version, 'revision' => $draft->baseRevision, 'dependencies' => $dependencies];
    }

    /** @param array<string, mixed> $fresh */
    private function refreshComparison(EditPage $page, array $fresh): bool
    {
        if ($page->conflictDetails['fields'] === $fresh['fields']
            && ($page->conflictDetails['version'] ?? null) === $fresh['version']
            && $page->conflictDetails['revision'] === $fresh['revision']
            && $page->conflictDetails['dependencies'] === $fresh['dependencies']) {
            return false;
        }
        $changed = isset($page->conflictDetails['version']);
        $page->conflictDetails = array_replace($page->conflictDetails, $fresh);
        if ($changed) {
            $this->invalidateChoices($page);
        }

        return true;
    }

    private function invalidateChoices(EditPage $page): void
    {
        $page->conflictDetails['code'] = 'impact_changed';
        $page->conflictDetails['choices'] = [];
        $page->conflictDetails['plan'] = null;
    }

    private function chosenPatch(EditPage $page, string $key): DraftPatch
    {
        $review = $page->conflictDetails;
        $operations = [];
        foreach ($review['fields'] as $index => $row) {
            if (($review['choices'][$index] ?? null) === 'mine') {
                $operations[] = $row['op'];
            } elseif (($review['choices'][$index] ?? null) !== 'current') {
                throw new ContentException('confirmation_required', 409, 'Выберите вариант каждого поля.');
            }
        }

        return new DraftPatch($page->nodeId, $page->locale, $review['version'], $review['schema'], $key, $operations, $review['revision']);
    }

    /** @return list<array<string, mixed>> */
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
            if ($draft->body instanceof SectionBody) {
                $field = $op['fieldId'];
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
