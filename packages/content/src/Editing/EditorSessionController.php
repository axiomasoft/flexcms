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
        private readonly ContextStateHolder $contexts,
        private readonly Request $request,
        private readonly SharedSections $shared,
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

    public function binding(ExecutionContext $scope, Principal $user, string $nodeId, string $locale): string
    {
        return hash('sha256', json_encode([
            $scope->installationId,
            $scope->scope->scopeId,
            $scope->tenantId,
            $scope->restoreEpoch,
            $user->principalId(),
            $nodeId,
            $locale,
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

    public function loadServerDraft(EditPage $page, ExecutionContext $scope, DocumentRows $rows): DraftDocument
    {
        if ($page->resumeRevision !== null) {
            return $rows->read($scope, new RevisionKey(new DocumentKey($scope, $page->nodeId, $page->locale), $page->resumeRevision))->toDraftDocument();
        }

        return $rows->readDraft($scope, new DocumentKey($scope, $page->nodeId, $page->locale))
            ?? throw new ContentException('hidden', 404, "Draft '{$page->nodeId}' not found.");
    }

    public function mount(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        BlockTreeController $blocks,
        EditorSlotCoordinator $slots,
        ?object $pickupSnapshot,
    ): void {
        $principal = $authorizer->assertAllowed($scope, $viewer, 'preview', $page->nodeId);
        $page->editorBinding = $this->binding($scope, $principal, $page->nodeId, $page->locale);

        if (! $rows->readDraft($scope, new DocumentKey($scope, $page->nodeId, $page->locale)) instanceof DraftDocument
            && ($rows->findNode($scope, $page->nodeId)['kind'] ?? null) === NodeKind::Menu) {
            $authorizer->assertAllowed($scope, $viewer, 'write', $page->nodeId);
            $page->form = null;

            return;
        }

        $draft = $this->loadServerDraft($page, $scope, $rows);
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
        $page->clearImpactState();
        $page->baselineSectionValues = $form->kind === NodeKind::Section ? $form->sectionValues : [];
        $firstKey = $form->kind === NodeKind::Section ? array_key_first($form->sectionValues) : null;
        $page->activeSectionField = is_string($firstKey) ? $firstKey : null;
        $blocks->setInitialFocus($page);
        $slots->hydrate($page, $scope);
    }

    public function hydrate(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        ContentAuthorizer $authorizer,
        ConflictResolutionController $conflicts,
    ): void {
        $principal = $authorizer->assertAllowed($scope, $viewer, 'preview', $page->nodeId);
        if ($page->editorBinding !== $this->binding($scope, $principal, $page->nodeId, $page->locale)) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }
        if (isset($page->conflictDetails['fields'])) {
            $conflicts->assertConflictAccess(
                $page,
                $scope,
                $viewer,
                $authorizer,
                fn (ExecutionContext $s, Principal $u): string => $this->binding($s, $u, $page->nodeId, $page->locale),
            );
        }
    }

    public function reloadPersistedDraft(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        BlockTreeController $blocks,
        ?object $pickupSnapshot,
        ?string $prevInst,
        ?string $prevField,
        string $prevCtrl,
        bool $hasPendingLocalEdits,
    ): void {
        $page->resumeRevision = null;
        $fresh = $this->loadServerDraft($page, $scope, $rows);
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
        if ($prevInst !== null && $blocks->formContainsInstance($page, $prevInst)) {
            $page->focusInstance = $prevInst;
            $page->focusFieldId = $prevField;
            $page->focusControl = $prevCtrl;
        }
        if ($hasPendingLocalEdits) {
            $page->status = 'changed';
            $page->hasUnsavedChanges = true;
        } else {
            $page->status = 'accepted';
            $page->hasUnsavedChanges = false;
        }
    }

    public function discardDraft(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        SaveDraft $saveDraft,
    ): void {
        if (! $page->form instanceof FormState || $page->form->expectedVersion < 1) {
            throw new ContentException('stale_draft', 409, 'No active draft.');
        }
        $saveDraft->discardDraft($scope, $viewer, new DocumentKey($scope, $page->nodeId, $page->locale), $page->form->expectedVersion);
        $page->resetAfterDiscard();
        $page->redirect('/admin/pages');
    }
}
