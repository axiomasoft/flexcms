<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\DraftVersion;
use FlexCMS\Content\Preview\FieldTarget;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Content\Preview\PreviewSelection;
use FlexCMS\Content\Preview\PreviewSession;
use FlexCMS\Content\Preview\PreviewTicket;
use FlexCMS\Content\Preview\ResolveSelection;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates preview ticket issuance, inspector field selection, and staged/confirmed edits.
 */
final class InspectorSelectionController
{
    public function __construct(
        private readonly SharedSectionImpactController $impactController = new SharedSectionImpactController,
    ) {}

    public function preview(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        DraftDocument $draft,
        IssuePreview $issuePreview,
        ResolveSelection $resolveSelection,
        ?object $pickupSnapshot,
    ): void {
        $sessionId = PreviewSession::current();
        $page->activePreview = $issuePreview->handle(
            scope: $scope,
            viewer: $viewer,
            draftVersion: new DraftVersion(
                nodeId: $page->nodeId,
                locale: $page->locale,
                version: $draft->version,
                theme: $page->theme,
                siteAlias: $page->siteAlias,
            ),
            sessionId: $sessionId,
            sharedSections: $page->sharedSections,
            lockedValuesByInstance: $page->lockedValuesByInstance,
            themeDefaultsByBlock: $page->themeDefaultsByBlock,
            pickupSnapshot: $pickupSnapshot,
        );
        $page->selectedMarker = null;
        $page->selectedTarget = null;
        $page->selectedEdit = null;
        $page->selectionChoices = [];
        foreach ($page->activePreview->opaqueMarkers as $marker) {
            $target = $resolveSelection->handle($scope, $viewer, new PreviewSelection($page->activePreview->token, $marker, $sessionId));
            if (! $target->editable) {
                continue;
            }
            $page->selectionChoices[$marker] = $target->slot.' · '.implode(' → ', $target->instanceChain)
                .' · '.$target->fieldId.' · '.$target->layer.($target->itemKey !== null ? ' · '.$target->itemKey : '');
        }
        $page->activePane = 'preview';
    }

    public function selectField(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ResolveSelection $resolveSelection,
        string $ref,
        ?string $origin = null,
    ): void {
        if (! $page->activePreview instanceof PreviewTicket) {
            throw new ContentException('preview_required', 409, 'Preview must be issued before selecting a field.');
        }
        $target = $resolveSelection->handle(
            scope: $scope,
            viewer: $viewer,
            selection: new PreviewSelection(
                ticketToken: $page->activePreview->token,
                marker: $ref,
                sessionId: PreviewSession::current(),
                origin: $origin,
            ),
        );
        if ($target->matched && $target->nodeId !== $page->nodeId) {
            throw new ContentException('stale_selection', 409, 'Selection belongs to another editor document.');
        }
        $page->selectedTarget = $target;
        $page->selectedMarker = $target->matched ? $ref : null;
        $page->selectedOrigin = $origin;
        $page->selectedEdit = null;
        $page->selectionValue = '';
        if ($target->matched) {
            $page->focusInstance = $target->instance;
            $page->focusFieldId = $target->fieldId;
            $page->focusControl = "field:{$target->instance}:{$target->fieldId}";
        } else {
            $page->focusFieldId = null;
            $page->focusControl = 'block-list';
        }
    }

    public function prepareSelectedEdit(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        DraftDocument $draft,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        ResolveSelection $resolveSelection,
        ImpactPreview $impactPreview,
        bool $shared = false,
    ): void {
        $target = $this->verifiedSelection($page, $scope, $viewer, $authorizer, $resolveSelection);
        if ($page->hasUnsavedChanges) {
            throw new ContentException('unsaved_changes', 409, 'Save or cancel form changes before preparing a preview edit.');
        }
        $placement = $draft->body instanceof PageBody ? self::findPlacement($draft->body->slots, $target->instance) : null;
        if (! $placement instanceof Placement || ! $page->form instanceof FormState || $target->instance === null || $target->fieldId === null || $target->definition === null) {
            throw new ContentException('stale_selection', 409, 'Placement disappeared.');
        }
        $fieldSpec = FieldValueNormalizer::findFieldSpec($page->form->slots, $target->instance, $target->fieldId);
        $value = FieldValueNormalizer::normalizeUiValue($fieldSpec, $page->selectionValue, 'local');
        $spec = app(BlockRegistry::class)->require($target->definition)->fields[$target->fieldId];
        if (! FieldSchemaValidator::accepts($spec, $value)) {
            throw new ContentException('invalid_field', 422, 'Value does not match the selected field schema.');
        }
        $command = [
            'value' => $value,
            'instance' => $target->instance,
            'field' => $target->fieldId,
            'version' => $draft->version,
            'section' => null,
            'formDigest' => hash('sha256', json_encode($page->form->toLivewire(), JSON_THROW_ON_ERROR)),
        ];
        if ($shared) {
            if ($placement->preset === null) {
                throw new ContentException('section_required', 422, 'This is a local copy.');
            }
            $authorizer->assertAllowed($scope, $viewer, 'section_write', $placement->preset);
            $section = $rows->readDraft($scope, new DocumentKey($scope, $placement->preset, $page->locale));
            if (! $section?->body instanceof SectionBody) {
                throw new ContentException('section_required', 409, 'Open a section draft before editing it.');
            }
            $after = array_replace($section->body->values, [$target->fieldId => $value]);
            $impact = $this->impactController->sharedImpact(
                $page,
                $scope,
                $viewer,
                $authorizer,
                $rows,
                $impactPreview,
                $placement->preset,
                $target->fieldId,
                $section->body->values,
                $after,
            );
            $command += ['sectionVersion' => $section->version, 'before' => $section->body->values, 'after' => $after, 'impact' => $impact];
            $command['section'] = $placement->preset;
        }
        $page->selectedEdit = $command;
    }

    public function cancelSelectedEdit(EditPage $page): void
    {
        $page->selectedEdit = null;
        $page->selectionValue = '';
        $page->announcements[] = 'Изменение отменено';
    }

    public function confirmSelectedEdit(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        ResolveSelection $resolveSelection,
        ImpactPreview $impactPreview,
        SaveDraft $saveDraft,
    ): void {
        $this->verifiedSelection($page, $scope, $viewer, $authorizer, $resolveSelection);
        if ($page->selectedEdit === null) {
            throw new ContentException('confirmation_required', 409, 'Prepare the change first.');
        }
        if ($page->hasUnsavedChanges || $page->selectedEdit['formDigest'] !== hash('sha256', json_encode($page->form?->toLivewire(), JSON_THROW_ON_ERROR))) {
            throw new ContentException('unsaved_changes', 409, 'Form changed; save or cancel it before confirming.');
        }
        $command = $page->selectedEdit;
        $activePreview = $page->activePreview;
        if (! $activePreview instanceof PreviewTicket) {
            throw new ContentException('preview_required', 409, 'Select a current preview field first.');
        }
        DB::transaction(fn () => app(WorkScopeRunner::class)->run(
            app(SiteDataContext::class)->current(),
            function () use ($page, $scope, $viewer, $authorizer, $rows, $resolveSelection, $impactPreview, $saveDraft, $command, $activePreview): void {
                if ($command['section'] !== null) {
                    DB::statement('LOCK TABLE cms_documents, cms_document_variants, cms_drafts IN SHARE ROW EXCLUSIVE MODE');
                }
                $rows->lockNode($scope, $page->nodeId);
                $rows->lockDraft($scope, new DocumentKey($scope, $page->nodeId, $page->locale));
                $target = $this->verifiedSelection($page, $scope, $viewer, $authorizer, $resolveSelection);
                if ($target->instance !== $command['instance'] || $target->fieldId !== $command['field'] || $target->fieldId === null) {
                    throw new ContentException('stale_selection', 409, 'Selection changed.');
                }
                if ($command['section'] === null) {
                    $node = $page->nodeId;
                    $version = is_int($command['version'] ?? null) ? $command['version'] : 0;
                    $ops = [['op' => 'set_field', 'instance' => $target->instance, 'fieldId' => $target->fieldId, 'value' => $command['value']]];
                } else {
                    $node = is_string($command['section']) ? $command['section'] : '';
                    $authorizer->assertAllowed($scope, $viewer, 'section_write', $node);
                    $section = $rows->readDraft($scope, new DocumentKey($scope, $node, $page->locale));
                    if (! $section?->body instanceof SectionBody || $section->version !== $command['sectionVersion']) {
                        throw new ContentException('stale_selection', 409, 'Section changed; prepare again.');
                    }
                    /** @var array<string, mixed> $after */
                    $after = is_array($command['after'] ?? null) ? $command['after'] : [];
                    /** @var array<string, mixed> $savedImpact */
                    $savedImpact = is_array($command['impact'] ?? null) ? $command['impact'] : [];
                    $fresh = $this->impactController->sharedImpact(
                        $page,
                        $scope,
                        $viewer,
                        $authorizer,
                        $rows,
                        $impactPreview,
                        $node,
                        $target->fieldId,
                        $section->body->values,
                        $after,
                    );
                    if ($this->impactController->comparableImpact($fresh) !== $this->impactController->comparableImpact($savedImpact)) {
                        throw new ContentException('impact_changed', 409, 'Affected pages changed; prepare and confirm again.');
                    }
                    $version = $section->version;
                    $ops = [['op' => 'set_section_values', 'values' => [$target->fieldId => $command['value']]]];
                }
                $saveDraft->handle(
                    $scope,
                    $viewer,
                    new DraftPatch($node, $page->locale, $version, $activePreview->releaseId, 'inspector-'.bin2hex(random_bytes(12)), $ops),
                    lockedValuesByInstance: $page->lockedValuesByInstance,
                    themeDefaultsByBlock: $page->themeDefaultsByBlock,
                );
            },
        ));
        $page->selectedEdit = null;
        $page->selectedMarker = null;
        $page->selectedTarget = null;
        $page->selectionChoices = [];
        $page->activePreview = null;
        $page->mount($page->nodeId, $page->locale);
        $page->announcements[] = 'Изменение сохранено в черновик';
    }

    /** @param array<string, Slot> $slots */
    private static function findPlacement(array $slots, ?string $instance): ?Placement
    {
        if ($instance === null) {
            return null;
        }
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if ($placement->instance === $instance) {
                    return $placement;
                }
                if (($child = self::findPlacement($placement->slots, $instance)) instanceof Placement) {
                    return $child;
                }
            }
        }

        return null;
    }

    private function verifiedSelection(
        EditPage $page,
        SiteScope $scope,
        Viewer $viewer,
        ContentAuthorizer $authorizer,
        ResolveSelection $resolveSelection,
    ): FieldTarget {
        $authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
        if (! $page->activePreview instanceof PreviewTicket || $page->selectedMarker === null) {
            throw new ContentException('preview_required', 409, 'Select a current preview field first.');
        }
        $target = $resolveSelection->handle(
            $scope,
            $viewer,
            new PreviewSelection($page->activePreview->token, $page->selectedMarker, PreviewSession::current(), $page->selectedOrigin),
        );
        if (! $target->matched || ! $target->editable || $target->nodeId !== $page->nodeId) {
            throw new ContentException('forbidden', 403, 'Selected field is not writable here.');
        }

        return $target;
    }
}
