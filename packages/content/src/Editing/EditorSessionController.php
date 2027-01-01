<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Data\EditorContext;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Coordinates editor session admission, scope binding, mount/hydrate lifecycle,
 * draft loading, post-save reload, and draft discard outside the Livewire view class.
 */
final readonly class EditorSessionController
{
    public function __construct(
        private ContextStateHolder $contexts,
        private Request $request,
        private SharedSections $shared,
        private DocumentRows $rows,
        private ContentAuthorizer $authorizer,
    ) {}

    public function resolveSiteAndPrincipal(): EditorContext
    {
        $this->request->attributes->set('content.resolved_site', null);
        $scope = $this->contexts->current();
        if (! $scope instanceof ExecutionContext) {
            throw new ContentException('hidden', 404, 'Site context not bound.', meta: ['site' => null]);
        }

        $siteId = $scope->scope->scopeId;
        $this->request->attributes->set('content.resolved_site', $siteId);
        $principal = $this->contexts->principal() ?? $this->request->user();
        if (! $principal instanceof Principal) {
            throw new ContentException('authentication_required', 401, 'Authentication required.', meta: ['site' => $siteId]);
        }

        return new EditorContext($scope, $principal);
    }

    public function assertBinding(EditPage $page, ExecutionContext $scope, Principal $principal): void
    {
        if ($page->editorBinding !== $this->binding($page, $scope, $principal)) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }
    }

    private function binding(EditPage $page, ExecutionContext $scope, Principal $user): string
    {
        return hash('sha256', json_encode([
            $scope->installationId,
            $scope->appId,
            $scope->scope->scopeType,
            $scope->scope->scopeId,
            $scope->tenantId,
            $scope->restoreEpoch,
            $user->principalId(),
            $page->nodeId,
            $page->locale,
        ], JSON_THROW_ON_ERROR));
    }

    public function originalDraft(EditPage $page, ExecutionContext $scope): DraftDocument
    {
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before loading original draft.');
        }

        return DraftDocument::fromEnvelopeArray(
            $scope,
            $page->form->kind,
            json_decode(Crypt::decryptString($page->draftBase), true, flags: JSON_THROW_ON_ERROR),
            $page->form->expectedVersion,
            $page->form->baseRevision,
        );
    }

    public function loadServerDraft(EditPage $page, ExecutionContext $scope): DraftDocument
    {
        if ($page->resumeRevision !== null) {
            return $this->rows->read($scope, new RevisionKey(new DocumentKey($scope, $page->nodeId, $page->locale), $page->resumeRevision))->toDraftDocument();
        }

        return $this->draftTarget($page, $scope)['draft']
            ?? throw new ContentException('hidden', 404, "Draft '{$page->nodeId}' not found.");
    }

    /** @return array{documentId: string, kind: NodeKind, draft: ?DraftDocument} */
    private function draftTarget(EditPage $page, ExecutionContext $scope): array
    {
        $target = $this->rows->readDraftTarget($scope, new DocumentKey($scope, $page->nodeId, $page->locale));
        if ($target === null || ($page->mountedDocumentId !== '' && $target['documentId'] !== $page->mountedDocumentId)) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }

        return $target;
    }

    public function mount(
        EditPage $page,
        EditorContext $context,
        PageDraftMapper $mapper,
        BlockTreeController $blocks,
        EditorSlotCoordinator $slots,
        ?object $pickupSnapshot,
    ): void {
        $scope = $context->scope;
        $viewer = $context->viewer;
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'preview', $page->nodeId);
        $target = $this->draftTarget($page, $scope);
        $page->saveKey = 'panel-'.bin2hex(random_bytes(16));
        $page->mountedDocumentId = $target['documentId'];
        $page->editorBinding = $this->binding($page, $scope, $principal);

        // A menu revision is an unsaved selection. Remount always follows the current draft.
        $page->resumeRevision = null;
        $draft = $target['draft'];
        if (! $draft instanceof DraftDocument && $target['kind'] === NodeKind::Menu) {
            $this->authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
            $page->form = null;
            $page->status = 'loaded';
            $page->hasUnsavedChanges = false;
            $page->dirtySlotValues = $page->slotValues = $page->slotVersions = [];

            return;
        }

        if (! $draft instanceof DraftDocument) {
            throw new ContentException('hidden', 404, "Draft '{$page->nodeId}' not found.");
        }
        $page->sharedSections = array_replace($page->sharedSections, $this->shared->all($scope, $viewer, $page->locale));
        $form = $mapper->toForm(
            $scope,
            $viewer,
            $draft,
            sharedSectionsOverride: $page->sharedSections,
            lockedOverride: $page->lockedValuesByInstance,
            pickupSnapshot: $pickupSnapshot,
        );
        $page->form = $form;
        $page->draftBase = Crypt::encryptString($draft->canonicalJson());
        $page->status = 'loaded';
        $page->hasUnsavedChanges = false;
        $page->conflictDetails = null;
        $page->fieldErrors = null;
        $page->baselineSectionValues = $form->kind === NodeKind::Section ? $form->sectionValues : [];
        $firstKey = $form->kind === NodeKind::Section ? array_key_first($form->sectionValues) : null;
        $page->activeSectionField = is_string($firstKey) ? $firstKey : null;
        $blocks->setInitialFocus($page);
        $slots->hydrate($page, $scope);
    }

    public function hydrate(EditPage $page, EditorContext $context): void
    {
        $principal = $this->authorizer->assertAllowed($context->scope, $context->viewer, 'preview', $page->nodeId);
        $this->assertBinding($page, $context->scope, $principal);
        // Child actions hydrate independently of the Filament page. A handle may have changed owners.
        if ($this->rows->requireDocumentId($context->scope, $page->nodeId) !== $page->mountedDocumentId) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }
    }

    /** After a conflict the user still needs to review and save pending slot edits. */
    public function remountKeepingSlotEdits(EditPage $page): void
    {
        $pending = $page->dirtySlotValues;
        $page->mount($page->nodeId, $page->locale);
        $page->dirtySlotValues = $pending;
        $page->hasUnsavedChanges = $pending !== [];
    }

    public function reloadPersistedDraft(
        EditPage $page,
        EditorContext $context,
        PageDraftMapper $mapper,
        ?object $pickupSnapshot,
    ): DraftDocument {
        $scope = $context->scope;
        $viewer = $context->viewer;
        $page->resumeRevision = null;
        $fresh = $this->loadServerDraft($page, $scope);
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
        $page->conflictDetails = null;
        $page->fieldErrors = null;
        $page->saveKey = 'panel-'.bin2hex(random_bytes(16));
        $page->status = 'accepted';
        $page->hasUnsavedChanges = false;

        return $fresh;
    }

    public function discardDraft(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        SaveDraft $saveDraft,
    ): void {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
        $this->assertBinding($page, $scope, $principal);
        if (! $page->form instanceof FormState || $page->form->expectedVersion < 1) {
            throw new ContentException('stale_draft', 409, 'No active draft.');
        }
        $saveDraft->discardDraft(
            $scope, $viewer, new DocumentKey($scope, $page->nodeId, $page->locale), $page->form->expectedVersion,
            expectedDocumentId: $page->mountedDocumentId,
        );
        $page->form = null;
        $page->resumeRevision = null;
        $page->activePreview = null;
        $page->pendingLocalEdits = [];
        $page->dirtySlotValues = [];
        $page->hasUnsavedChanges = false;
        $page->redirect('/admin/pages');
    }
}
