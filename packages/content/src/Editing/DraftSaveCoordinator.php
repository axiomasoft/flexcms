<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Contracts\SaveTransportHook;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Exceptions\SlotVersionConflictException;

final readonly class DraftSaveCoordinator
{
    public function __construct(
        private EditorSessionController $session,
        private ContentAuthorizer $authorizer,
        private DocumentRows $rows,
        private SharedSections $shared,
        private PageDraftMapper $mapper,
        private SaveDraft $saveDraft,
        private EditorSlotCoordinator $slots,
        private ConflictResolutionController $conflicts,
        private CollectReferences $references,
        private SaveTransportHook $transport = new NoopSaveTransportHook,
    ) {}

    public function save(EditPage $page, ?string $operationKey, ?object $pickupSnapshot): void
    {
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before save.');
        }
        $context = $this->session->resolveSiteAndPrincipal();
        $scope = $context->scope;
        $viewer = $context->viewer;
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
        if ($page->editorBinding !== $this->session->binding($scope, $principal, $page->nodeId, $page->locale)) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }

        $sections = array_replace($page->sharedSections, $this->shared->all($scope, $viewer, $page->locale));
        $base = $this->session->loadServerDraft($page, $scope, $this->rows);
        if ($base->version !== $page->form->expectedVersion) {
            $base = $this->session->originalDraft($page, $scope);
        }
        $patch = $this->mapper->patch(
            $scope, $viewer, $page->form, $base, $operationKey ?? $page->saveKey, $sections, $page->lockedValuesByInstance,
        )->forEditorNode($page->nodeId);
        $writeHost = ! $patch->isEmpty() || $page->resumeRevision !== null;
        if (! $writeHost && $page->dirtySlotValues === []) {
            $page->status = 'loaded';
            $page->hasUnsavedChanges = false;
            $page->fieldErrors = null;

            return;
        }

        // Do not change the form until both the host and every atomic slot have committed.
        try {
            $receipt = $this->slots->persistPageSave(
                $page,
                $scope,
                $this->rows,
                $patch,
                function () use ($writeHost, $scope, $viewer, $page, $patch, $base, $sections): ?DraftReceipt {
                    if (! $writeHost) {
                        // Slot-only saves still require host write access inside the transaction.
                        $this->authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);

                        return null;
                    }

                    return $this->saveDraft->handle(
                        $scope,
                        $viewer,
                        $patch,
                        $page->resumeRevision === null ? null : $base,
                        $page->lockedValuesByInstance,
                        $sections,
                        $page->themeDefaultsByBlock,
                    );
                },
            );
        } catch (SlotVersionConflictException $error) {
            if ($writeHost || $operationKey !== null || $error->source !== 'slot:seo'
                || $error->actualVersion === null || $error->actualVersion <= $error->expectedVersion) {
                throw $error;
            }

            // Only the slots were edited. Refresh the host after rollback and keep the edits for review.
            $pending = $page->dirtySlotValues;
            $page->mount($page->nodeId, $page->locale);
            $page->dirtySlotValues = $pending;
            $page->hasUnsavedChanges = true;
            $page->lastReceipt = null;
            $page->status = 'stale';

            return;
        } catch (ContentException $error) {
            $this->handleFailure($page, $scope, $viewer, $patch, $operationKey, $error);

            return;
        }

        if ($receipt instanceof DraftReceipt && $this->transport->shouldDropAfterWrite($scope, $patch, $receipt)) {
            $page->saveKey = $patch->operationKey;
            $page->status = 'unknown';
            $page->hasUnsavedChanges = true;

            return;
        }

        $page->sharedSections = $sections;
        $fresh = $this->session->reloadPersistedDraft($page, $scope, $viewer, $this->rows, $this->mapper, $pickupSnapshot);
        // Only attribute the final SEO version to this save if a subsequent writer has not overtaken it.
        if ($receipt instanceof DraftReceipt && isset($page->dirtySlotValues['seo']) && $fresh->version === $patch->expectedVersion + 2) {
            $hash = $fresh->canonicalHash();
            $receipt = new DraftReceipt(
                $patch->nodeId, $patch->locale, $fresh->version, $fresh->baseRevision,
                $receipt->operationKey, $receipt->inputHash, $hash, $receipt->replayed,
                $this->references->handle($scope, new ValidatedDocument($fresh, $hash)),
            );
        }
        $page->lastReceipt = $receipt;
        $this->slots->hydrate($page, $scope);
    }

    private function handleFailure(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        DraftPatch $patch,
        ?string $operationKey,
        ContentException $error,
    ): void {
        if ($error->httpStatus === 409) {
            $page->status = 'stale';
            if ($error->errorCode === 'stale_draft' && $operationKey === null
                && $page->form instanceof FormState && $page->form->kind !== NodeKind::Menu && $page->draftBase !== '') {
                $this->conflicts->openConflict(
                    $page,
                    $scope,
                    $viewer,
                    $this->authorizer,
                    $this->rows,
                    $this->mapper,
                    $this->session->originalDraft($page, $scope),
                    fn (ExecutionContext $s): DraftDocument => $this->session->loadServerDraft($page, $s, $this->rows),
                    fn (ExecutionContext $s, Principal $p): string => $this->session->binding($s, $p, $page->nodeId, $page->locale),
                    $page->sharedSections,
                    $patch,
                );

                return;
            }
            $page->conflictDetails = [
                'code' => $error->errorCode,
                'message' => $error->getMessage(),
                'errors' => $error->errors,
            ];
        } elseif ($error->httpStatus === 422) {
            $page->status = 'field_error';
            $page->fieldErrors = $error->errors;
            if ($error->errorCode === 'invalid_slug' && ($error->errors[0]['field'] ?? null) === 'slug') {
                $page->hasUnsavedChanges = true;

                return;
            }
            if (isset($error->errors[0]['field'])) {
                $parts = explode('.', $error->errors[0]['field'], 2);
                $page->focusInstance = $parts[0];
                $page->focusFieldId = $parts[1] ?? $page->focusFieldId;
            }
        } elseif ($error->httpStatus === 403 || $error->httpStatus === 401) {
            $page->status = 'denied';
            $page->form = null;
            $page->activePreview = null;
            $page->selectedTarget = null;
        }
        throw $error;
    }
}
