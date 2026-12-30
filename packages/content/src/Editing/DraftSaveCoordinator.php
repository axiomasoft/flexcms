<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Contracts\SaveTransportHook;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Support\Facades\Crypt;

/**
 * Coordinates serialized draft saves, unknown(k) retries via SaveTransportHook,
 * queued local edit replay, focus restoration, and conflict/error state transitions.
 */
final class DraftSaveCoordinator
{
    /**
     * @param  list<array<string, mixed>>  $pendingLocalEdits
     * @param  callable(ExecutionContext): DraftDocument  $loadDraft
     * @param  callable(ExecutionContext): DraftDocument  $originalDraft
     * @param  callable(ExecutionContext, Principal): string  $bindingOf
     */
    public function save(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        SaveDraft $saveDraft,
        BlockTreeController $blocks,
        PageMetadataController $metadata,
        ConflictResolutionController $conflicts,
        callable $loadDraft,
        callable $originalDraft,
        callable $bindingOf,
        ?string $operationKey,
        ?DraftPatch &$inFlightPatch,
        array &$pendingLocalEdits,
        ?object $pickupSnapshot,
        ?string $prevInst,
        ?string $prevField,
        string $prevCtrl,
    ): void {
        $principal = $authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
        if ($page->editorBinding !== $bindingOf($scope, $principal)) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before save.');
        }

        $originalSections = $page->sharedSections;
        $page->sharedSections = array_replace($originalSections, app(SharedSections::class)->all($scope, $viewer, $page->locale));
        $patch = null;

        try {
            if ($page->status === 'unknown' && $inFlightPatch instanceof DraftPatch) {
                $patch = $inFlightPatch;
            } else {
                $base = $loadDraft($scope);
                if ($base->version !== $page->form->expectedVersion) {
                    $base = $originalDraft($scope);
                }
                $key = $operationKey ?? (($page->resumeRevision === null ? 'panel-' : 'menu-resume-').bin2hex(random_bytes(8)));
                $patch = $mapper->patch($scope, $viewer, $page->form, $base, $key, $page->sharedSections, $page->lockedValuesByInstance);
                if ($patch->isEmpty() && $page->resumeRevision === null) {
                    $page->status = 'loaded';
                    $page->hasUnsavedChanges = false;

                    return;
                }
                $inFlightPatch = $patch;
            }

            $page->status = 'submitting';
            $receipt = $saveDraft->handle(
                $scope,
                $viewer,
                $patch,
                $page->resumeRevision === null ? null : $loadDraft($scope),
                $page->lockedValuesByInstance,
                $page->sharedSections,
                $page->themeDefaultsByBlock,
            );

            $transportHook = app()->bound(SaveTransportHook::class)
                ? app(SaveTransportHook::class)
                : new NoopSaveTransportHook;
            if ($transportHook->shouldDropAfterWrite($scope, $patch, $receipt)) {
                $page->status = 'unknown';
                $page->hasUnsavedChanges = true;

                return;
            }

            $page->resumeRevision = null;
            $page->lastReceipt = $receipt;
            $inFlightPatch = null;

            $fresh = $loadDraft($scope);
            $page->draftBase = Crypt::encryptString($fresh->canonicalJson());
            $page->form = $mapper->toForm(
                $scope,
                $viewer,
                $fresh,
                sharedSectionsOverride: $page->sharedSections,
                lockedOverride: $page->lockedValuesByInstance,
                pickupSnapshot: $pickupSnapshot,
            );
            if ($page->form->kind === NodeKind::Section) {
                $page->baselineSectionValues = $page->form->sectionValues;
                $page->activeSectionField ??= is_string($k = array_key_first($page->form->sectionValues)) ? $k : null;
            }

            if ($pendingLocalEdits !== []) {
                $queued = $pendingLocalEdits;
                $pendingLocalEdits = [];
                foreach ($queued as $edit) {
                    if (($edit['kind'] ?? '') === 'set_page_metadata') {
                        $metadata->applyPageMetadataToForm($page, $edit['fieldId'], $edit['value']);
                    } else {
                        $blocks->applyLocalFieldToForm(
                            $page,
                            (string) $edit['instance'],
                            (string) $edit['fieldId'],
                            $edit['value'],
                            (string) $edit['mode'],
                        );
                    }
                }
                $page->status = 'changed';
                $page->hasUnsavedChanges = true;
            } else {
                $page->status = 'accepted';
                $page->hasUnsavedChanges = false;
            }

            if ($prevInst !== null && $blocks->formContainsInstance($page, $prevInst)) {
                $page->focusInstance = $prevInst;
                $page->focusFieldId = $prevField;
                $page->focusControl = $prevCtrl;
            }

            $page->conflictDetails = null;
            $page->fieldErrors = null;
        } catch (ContentException $e) {
            $inFlightPatch = null;
            if ($e->httpStatus === 409) {
                $page->status = 'stale';
                if ($e->errorCode === 'stale_draft' && $operationKey === null && $patch instanceof DraftPatch
                    && $page->form instanceof FormState && $page->form->kind !== NodeKind::Menu && $page->draftBase !== '') {
                    $conflicts->openConflict(
                        $page,
                        $scope,
                        $viewer,
                        $authorizer,
                        $rows,
                        $mapper,
                        $originalDraft($scope),
                        $loadDraft,
                        $bindingOf,
                        $originalSections,
                        $patch,
                    );

                    return;
                }
                $page->conflictDetails = [
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                    'errors' => $e->errors,
                ];
            } elseif ($e->httpStatus === 422) {
                $page->status = 'field_error';
                $page->fieldErrors = $e->errors;
                if (isset($e->errors[0]['field'])) {
                    $parts = explode('.', $e->errors[0]['field'], 2);
                    $page->focusInstance = $parts[0];
                    $page->focusFieldId = $parts[1] ?? $page->focusFieldId;
                }
            } elseif ($e->httpStatus === 403 || $e->httpStatus === 401) {
                $page->status = 'denied';
                $page->form = null;
                $page->activePreview = null;
                $page->selectedTarget = null;
            }
            throw $e;
        }
    }
}
