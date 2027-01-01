<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use Flex\Access\Contracts\AccessChecker;
use Flex\AdminKit\Events\EntityDeleted;
use Flex\AdminKit\Foundation\FormSlotCoordinator;
use Flex\Content\Contracts\SaveTransportHook;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\Editing\DraftReceipt;
use Flex\Content\Editing\EditorSlotCoordinator;
use Flex\Content\Editing\PageDraftMapper;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Editing\ResolveField;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\Editing\SharedSections;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Operations\SavePageDraftOperation;
use Flex\Content\Operations\SavePageSeoOperation;
use Flex\Content\Preview\BlockPreviewRegistry;
use Flex\Content\Preview\PreviewTicket;
use Flex\Content\SaveDraft as ContentSaveDraft;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Panels\Data\NavGroupContribution;
use Flex\Panels\Data\SlotContext;
use Flex\Panels\Exceptions\SlotVersionConflictException;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Registries\SlotRegistry;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Operations\UpsertRedirectOperation;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Redirects\RedirectRepository;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use Flex\Seo\Admin\SeoMetaTabSlot;
use Flex\Seo\Admin\SeoOverviewPage;
use Flex\Seo\Admin\SeoPanelContribution;
use Flex\Seo\Operations\ManageSeoRedirectOperation;
use Flex\Seo\Operations\UpdateSeoMetaOperation;
use Flex\Seo\Repositories\SeoMetaRepository;
use Flex\Seo\SeoServiceProvider;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\Support\AssertsQueryBudget;

/**
 * End-to-end J03 verification:
 * - Declarative `SeoPanelContribution` mounts group after `content`, lazy nav target, and slot handler.
 * - Editing SEO on a published `content.document` writes strictly to `PageBody.seo` (`cms_drafts`)
 *   and does NOT mutate live published HTML until the next atomic release.
 * - `seo_meta_revisions` rejects `content.document` via both repository guard and PG CHECK constraint.
 * - Non-CMS entities use `seo_meta_revisions` with CAS `409 version_conflict` (`slot:seo`) + rollback
 *   and `EntityDeleted` cleanup.
 * - Redirects delegate strictly to `pub_redirects`.
 * - Missing `seo.meta.edit` permission fails closed (403).
 */
final class SeoRevisionIsolationTest extends PublicationTestCase
{
    use AssertsQueryBudget;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->runMigration($root.'/packages/seo/database/migrations/2026_12_31_000100_create_seo_meta_revisions.php');
    }

    public function test_j03_seo_revision_isolation_non_cms_slots_redirects_and_authorization(): void
    {
        $conn = $this->conn();
        $ctx = $this->makeContext();
        $app = $this->app ?? throw new \LogicException('App not initialized.');

        // 1. Mount SeoPanelContribution without touching core/panels or AdminPanelProvider.
        $slots = new SlotRegistry;
        $nav = NavigationRegistry::withCoreGroups();
        $panelRegistry = (new PanelContributionRegistry(navigation: $nav, slots: $slots))
            ->register(SeoPanelContribution::contribution());

        $groupIds = array_map(static fn (NavGroupContribution $g): string => $g->id, $nav->groups('admin'));
        self::assertSame('content', $groupIds[0]);
        self::assertSame('seo', $groupIds[1]);
        self::assertFalse(SeoOverviewPage::shouldRegisterNavigation());
        self::assertCount(1, $panelRegistry->slotsFor(SeoMetaTabSlot::HOST_REGION, 'admin'));

        $resolver = $this->makeResolver($conn);

        // 2. Publish r1 of a page document with SEO title "Live Title v1".
        $pageId = self::DOC_DELIVERY;
        $r1 = $this->createAndSeal($ctx, $pageId, 'delivery', NodeKind::Page, 'delivery', 'Delivery', [
            'parentId' => null,
            'slug' => 'delivery',
            'seo' => ['title' => 'Live Title v1', 'description' => 'Initial desc', 'index' => true],
            'slots' => ['main' => []],
        ], 'op-seo-r1');

        $this->publishDocs($ctx, 1, null, [
            $pageId => [
                'ru' => [
                    'revision' => $r1['revision'],
                    'document' => ['seo' => ['title' => 'Live Title v1', 'description' => 'Initial desc', 'index' => true]],
                    'slug' => 'delivery',
                    'seo' => ['title' => 'Live Title v1', 'index' => true],
                ],
            ],
        ], 'op-pub-r1');

        $liveBefore = $resolver->handle($ctx, null, new PageRequest('/delivery'));
        self::assertSame(200, $liveBefore->status);
        self::assertSame('Live Title v1', $liveBefore->seo['title'] ?? null);

        // 3. Edit SEO on the published page via SeoMetaTabSlot -> UpdateSeoMetaOperation -> SavePageSeoOperation.
        $seoRepo = new SeoMetaRepository($conn);
        $allowAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        $savePageSeo = new SavePageSeoOperation(new ContextStateHolder, $conn, ContentSaveDraft::forConnection($conn, $allowAll));
        $updateOp = new UpdateSeoMetaOperation($seoRepo, $allowAll, $savePageSeo);
        $slotHandler = new SeoMetaTabSlot($seoRepo, $updateOp, static fn (): Principal => $app->make(Principal::class), $savePageSeo);
        $slots->registerHandler(SeoMetaTabSlot::SLOT_ID, $slotHandler);

        $events = new Dispatcher($app);
        $events->listen(EntityDeleted::class, static function (EntityDeleted $event) use ($seoRepo): void {
            $seoRepo->deleteForEntity($event->executionContext, $event->entityType, $event->entityId, $event->locale);
        });
        $coordinator = new FormSlotCoordinator($slots, $app, $events);
        $app->instance(FormSlotCoordinator::class, $coordinator);
        $app->instance(Principal::class, $this->makePrincipal());

        $editorSlots = new EditorSlotCoordinator($coordinator);
        $hydrated = $editorSlots->hydrateForDocument($ctx, $pageId, 'ru');
        self::assertSame('Live Title v1', $hydrated['states']['seo']->data['metaTitle'] ?? null);
        $draftVersion = $hydrated['states']['seo']->version;

        $editorSlots->persistForDocument(
            connection: $conn,
            ctx: $ctx,
            nodeId: $pageId,
            locale: 'ru',
            formData: ['slots' => ['seo' => ['metaTitle' => 'Draft SEO Title v2']]],
            persistHost: static fn (array $hostData): bool => true,
            expectedSlotVersions: ['seo' => $draftVersion],
        );

        // ZERO rows for content.document in seo_meta_revisions!
        self::assertSame(0, $conn->table('seo_meta_revisions')->where('entity_type', 'content.document')->count());

        // Live published HTML STILL serves "Live Title v1" until next release!
        $liveAfterDraft = $resolver->handle($ctx, null, new PageRequest('/delivery'));
        self::assertSame('Live Title v1', $liveAfterDraft->seo['title'] ?? null);

        // Draft contains "Draft SEO Title v2".
        $draftSeo = $savePageSeo->readDraftSeo($ctx, $pageId, 'ru');
        self::assertSame('Draft SEO Title v2', $draftSeo['seo']['title'] ?? null);

        // Seal r2 and publish release 2 -> now live serves "Draft SEO Title v2".
        $sealer = SealRevision::forConnection($conn, $allowAll, new CollectReferences);
        $r2 = $sealer->sealDocument($ctx, new RevisionRequest($pageId, 'ru', $draftSeo['version'], 'draft'), $this->makePrincipal());
        $this->publishDocs($ctx, 2, 1, [
            $pageId => [
                'ru' => [
                    'revision' => $r2['revision'],
                    'document' => ['seo' => $draftSeo['seo']],
                    'slug' => 'delivery',
                    'seo' => $draftSeo['seo'],
                ],
            ],
        ], 'op-pub-r2');

        $liveAfterRelease = $resolver->handle($ctx, null, new PageRequest('/delivery'));
        self::assertSame('Draft SEO Title v2', $liveAfterRelease->seo['title'] ?? null);

        // 4. PG CHECK constraint rejects direct insert of content.document into seo_meta_revisions.
        try {
            $conn->statement(
                'INSERT INTO seo_meta_revisions (installation_id, site_id, entity_type, entity_id, locale, revision, meta_title, version)
                 VALUES (?, ?, ?, ?, ?, NULL, ?, 1)',
                [$ctx->installationId, $ctx->scope->scopeId, 'content.document', $pageId, 'ru', 'Illegal'],
            );
            self::fail('Expected CHECK constraint to reject content.document in seo_meta_revisions.');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }

        // 5. Non-CMS entity uses seo_meta_revisions with CAS 409 version_conflict & rollback.
        $productId = '01950000-0000-7000-8000-000000009001';
        $connName = method_exists($conn, 'getName') ? $conn->getName() : null;
        $nonCmsCtx = new SlotContext(
            slotId: 'seo',
            entityType: 'store.product',
            entityId: $productId,
            executionContext: $ctx,
            hostConnection: is_string($connName) ? $connName : null,
            locale: 'ru',
        );
        $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Widget Pro'], 0);
        $savedNonCms = $seoRepo->findDraft($ctx, 'store.product', $productId, 'ru');
        self::assertNotNull($savedNonCms);
        self::assertSame(1, $savedNonCms->version);
        self::assertSame('Widget Pro', $savedNonCms->metaTitle);

        try {
            $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Stale Override'], 0);
            self::fail('Expected SlotVersionConflictException (409).');
        } catch (SlotVersionConflictException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('slot:seo', $e->source);
        }

        // Seal revision & cleanup via EntityDeleted.
        $seoRepo->sealRevision($ctx, 'store.product', $productId, 'ru', 1);
        self::assertNotNull($seoRepo->findRevision($ctx, 'store.product', $productId, 'ru', 1));
        $coordinator->notifyDeleted('store.product', $productId, $ctx, 'ru');
        self::assertSame(0, $conn->table('seo_meta_revisions')->where('entity_id', $productId)->count());

        // 6. Redirects delegate strictly to pub_redirects.
        $redirectOp = new ManageSeoRedirectOperation(
            new UpsertRedirectOperation(new ContextStateHolder, new RedirectManager(new RedirectRepository($conn))),
        );
        $redirResult = $redirectOp->handle($ctx, '/old-seo', '/delivery', 301, true, 'ru');
        self::assertSame('/old-seo', $redirResult['sourcePath']);
        self::assertSame(1, $conn->table('pub_redirects')->where('source_path', '/old-seo')->count());

        // 7. Missing seo.meta.edit fails closed (403).
        $denyAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $deniedOp = new UpdateSeoMetaOperation($seoRepo, $denyAll, $savePageSeo);
        try {
            $deniedOp->handle($ctx, 'store.product', $productId, 'ru', ['metaTitle' => 'Nope'], 0, $this->makePrincipal());
            self::fail('Expected 403 permission denial.');
        } catch (RuntimeException $e) {
            self::assertSame(403, $e->getCode());
        }
    }

    /** @return array{EditPage, DocumentRows, ExecutionContext, ContextStateHolder} */
    private function mountPageEditor(?AccessChecker $checker = null, string $handle = 'delivery', string $pageId = self::DOC_DELIVERY): array
    {
        $conn = $this->conn();
        $ctx = $this->makeContext();
        $principal = $this->makePrincipal();
        $app = $this->app ?? throw new \LogicException('App not initialized.');

        $blockRegistry = new BlockRegistry(
            releaseId: 'b1',
            baseRelease: 'b1',
            profile: 'cms',
            blocks: [],
            themes: [],
            projects: [],
            assets: new ReleaseAssets('b1', 'b1', 'cms', [], [], [], 'manifest.json', '/tmp', []),
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: '/tmp',
            checksum: str_repeat('a', 64),
        );
        $resolveField = new ResolveField;
        $previewRegistry = new BlockPreviewRegistry;
        $mapper = new PageDraftMapper($blockRegistry, new PageMetadataInput, $resolveField, previewRegistry: $previewRegistry);
        $validator = new ValidateDocument($blockRegistry, $resolveField);
        $allowAll = $checker ?? new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        $authorizer = new ContentAuthorizer($allowAll);
        $rows = new DocumentRows($conn);
        $sharedSections = new SharedSections($rows, $authorizer);
        $hostSaveDraft = new ContentSaveDraft($rows, $authorizer, $allowAll, $validator, $mapper, $blockRegistry, new CollectReferences);

        $slots = new SlotRegistry;
        (new PanelContributionRegistry(navigation: NavigationRegistry::withCoreGroups(), slots: $slots))
            ->register(SeoPanelContribution::contribution());
        $seoRepo = new SeoMetaRepository($conn);
        $savePageSeo = new SavePageSeoOperation(new ContextStateHolder, $conn, ContentSaveDraft::forConnection($conn, $allowAll));
        $slotHandler = new SeoMetaTabSlot($seoRepo, new UpdateSeoMetaOperation($seoRepo, $allowAll, $savePageSeo), static fn (): Principal => $principal, $savePageSeo);
        $slots->registerHandler(SeoMetaTabSlot::SLOT_ID, $slotHandler);
        $coordinator = new FormSlotCoordinator($slots, $app, new Dispatcher($app));

        $app->instance('request', Request::create('/admin/pages'));
        $app->instance('encrypter', new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $app->instance('auth', $this->makeAuthFactory($principal));
        $contexts = new ContextStateHolder;
        $contexts->bind($ctx);
        $contexts->setPrincipal($principal);
        $app->instance(ContextStateHolder::class, $contexts);
        $app->instance(ExecutionContext::class, $ctx);
        $app->instance(Principal::class, $principal);
        $app->instance(DocumentRows::class, $rows);
        $app->instance(BlockRegistry::class, $blockRegistry);
        $app->instance(ResolveField::class, $resolveField);
        $app->instance(BlockPreviewRegistry::class, $previewRegistry);
        $app->instance(PageDraftMapper::class, $mapper);
        $app->instance(ValidateDocument::class, $validator);
        $app->instance(ContentAuthorizer::class, $authorizer);
        $app->instance(SharedSections::class, $sharedSections);
        $app->instance(ContentSaveDraft::class, $hostSaveDraft);
        $app->instance(FormSlotCoordinator::class, $coordinator);

        (new DocumentManager($conn))->create($ctx, $handle, NodeKind::Page, 'ru', 'delivery', 'Delivery', documentId: $pageId);
        $initialEnvelope = [
            'format' => 1,
            'schemaVersion' => 1,
            'siteId' => $ctx->scope->scopeId,
            'documentId' => $pageId,
            'nodeId' => $pageId,
            'locale' => 'ru',
            'parentId' => null,
            'slug' => 'delivery',
            'seo' => ['title' => 'Initial SEO', 'index' => true],
            'slots' => ['main' => []],
        ];
        ContentSaveDraft::forConnection($conn, $allowAll)->saveDocument(
            ctx: $ctx,
            patch: new DocumentDraftPatch(
                documentId: $pageId,
                locale: 'ru',
                expectedVersion: 0,
                operationKey: 'op-editpage-init',
                patch: $initialEnvelope,
            ),
            principal: $principal,
        );

        $editPage = new EditPage;
        $editPage->mount($pageId, 'ru');

        return [$editPage, $rows, $ctx, $contexts];
    }

    #[TestWith(['save'])]
    #[TestWith(['slot'])]
    #[TestWith(['discard'])]
    #[TestWith(['cancel'])]
    #[TestWith(['hydrate'])]
    public function test_child_editor_cannot_follow_a_handle_to_another_document_after_mount(string $action): void
    {
        [, $rows, $ctx] = $this->mountPageEditor();
        $editor = new EditPage;
        $editor->mount('delivery', 'ru');
        if ($action === 'slot') {
            $editor->setSlotField('seo', 'metaTitle', 'Pending');
        } else {
            $editor->setPageMetadata('slug', 'unsaved');
        }
        $editor->hydrate();
        $originalKey = $editor->saveKey;
        if ($action === 'cancel') {
            $editor->status = 'unknown';
            $editor->setPageMetadata('title', 'Queued title');
        }

        $other = new DocumentKey($ctx, self::DOC_PROMO, 'ru');
        (new DocumentManager($this->conn()))->create($ctx, 'replacement', NodeKind::Page, 'ru', 'other', 'Other', documentId: self::DOC_PROMO);
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $app->make(ContentSaveDraft::class)->saveDocument($ctx, new DocumentDraftPatch(
            self::DOC_PROMO, 'ru', 0, 'replacement', [
                'format' => 1,
                'schemaVersion' => 1,
                'nodeId' => self::DOC_PROMO,
                'locale' => 'ru',
                'slug' => 'other',
                'seo' => ['title' => 'Other', 'index' => true],
                'slots' => ['main' => []],
            ],
        ), $this->makePrincipal());

        $transfer = function () use ($ctx): void {
            $documents = $this->conn()->table('cms_documents')->where('installation_id', $ctx->installationId)
                ->where('site_id', $ctx->scope->scopeId);
            (clone $documents)->where('document_id', self::DOC_DELIVERY)->update(['handle' => 'previous-delivery']);
            $documents->where('document_id', self::DOC_PROMO)->update(['handle' => 'delivery']);
        };
        if ($action === 'save' || $action === 'slot') {
            // Transfer after the host draft read but before the editor acquires its locks.
            DB::connection()->beforeStartingTransaction(static function () use (&$transfer): void {
                if ($transfer !== null) {
                    $transfer();
                    $transfer = null;
                }
            });
        } else {
            $transfer();
        }

        try {
            match ($action) {
                'hydrate' => $editor->hydrate(),
                'discard' => $editor->discardDraft(),
                'cancel' => $editor->discardUnsaved(),
                default => $editor->save(),
            };
            self::fail('The stale editor must not follow the handle to a different document at v1.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
        self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
        self::assertSame(1, $rows->readDraft($ctx, $other)?->version);
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertSame($originalKey, $editor->saveKey);
        if ($action === 'cancel') {
            self::assertSame('Queued title', $editor->pendingLocalEdits[0]['value'] ?? null);
        }
    }

    public function test_discard_unsaved_closes_the_preview_and_forgets_the_pending_confirmation_and_image_target(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $editor->activePane = 'preview';
        $editor->activePreview = PreviewTicket::fromLivewire(['nodeId' => self::DOC_DELIVERY, 'draftVersion' => 1]);
        $editor->selectedMarker = 'selection';
        $editor->selectedEdit = ['field' => 'heading', 'value' => 'Changed'];
        $editor->selectionValue = 'Changed';
        $editor->imageTarget = ['hero', 'image'];
        $editor->setSlotField('seo', 'metaTitle', 'Pending');

        $editor->discardUnsaved();

        self::assertNull($editor->selectedEdit);
        self::assertNull($editor->selectedMarker);
        self::assertSame('', $editor->selectionValue);
        self::assertNull($editor->activePreview);
        self::assertSame('form', $editor->activePane);
        self::assertNull($editor->imageTarget);
        self::assertSame([], $editor->dirtySlotValues);
        self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
        try {
            $editor->selectField('selection');
            self::fail('The cancelled preview must not accept further selections');
        } catch (ContentException $error) {
            self::assertSame('preview_required', $error->errorCode);
        }
    }

    public function test_uppercase_uuid_in_the_stored_document_still_matches_the_locked_row(): void
    {
        $id = '01950000-0000-7000-8000-00000000ABCD';
        [$editor, $rows, $ctx] = $this->mountPageEditor(pageId: $id);
        $editor->setPageMetadata('slug', 'case-check');
        $editor->save();
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, 'delivery', 'ru'))?->version);
    }

    public function test_seo_resolves_the_same_site_scoped_key_as_the_editor_exactly_once(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor(handle: self::DOC_WEEKLY);
        (new DocumentManager($this->conn()))->create($ctx, self::DOC_DELIVERY, NodeKind::Page, 'ru', 'alias', 'Alias', documentId: self::DOC_PROMO);
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $slots = new EditorSlotCoordinator($app->make(FormSlotCoordinator::class));
        try {
            $slots->hydrateForDocument($ctx, self::DOC_DELIVERY, 'ru');
            self::fail('An ambiguous UUID must not expose either document.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
        try {
            $slots->persistForDocument(
                $this->conn(), $ctx, self::DOC_DELIVERY, 'ru',
                ['slots' => ['seo' => ['metaTitle' => 'Wrong document']]],
                static fn (): bool => true, ['seo' => 1],
            );
            self::fail('An ambiguous UUID must not update either document.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
        $editor->mount(self::DOC_WEEKLY, 'ru');
        self::assertSame('Initial SEO', $editor->slotValues['seo']['metaTitle']);
        $editor->setSlotField('seo', 'metaTitle', 'By handle');
        $editor->save();
        self::assertSame('By handle', $editor->form?->seo['title'] ?? null);
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_WEEKLY, 'ru'))?->version);
        $editor->setPageMetadata('slug', 'saved-by-handle');
        $editor->save();
        self::assertSame('saved-by-handle', $editor->form?->slug);
        self::assertSame(3, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_WEEKLY, 'ru'))?->version);
        self::assertNull($rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_PROMO, 'ru')));
    }

    public function test_page_metadata_input_replaces_the_pending_alias_instead_of_silently_losing_input(): void
    {
        [$editor] = $this->mountPageEditor();
        $editor->setSlotField('seo', 'metaTitle', 'First');
        $editor->setPageMetadata('title', 'Last');
        $editor->setPageMetadata('description', 'First description');
        $editor->setSlotField('seo', 'metaDescription', 'Last description');
        $editor->save();
        self::assertSame('Last description', $editor->form?->seo['description'] ?? null);
        self::assertSame('Last', $editor->form?->seo['title'] ?? null);
        self::assertSame(2, $editor->form->expectedVersion, 'Both aliases are owned by the same slot write.');
    }

    public function test_changed_slot_only_save_requires_review_before_retry(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $winner = clone $editor;
        $winner->setSlotField('seo', 'metaTitle', 'Another tab');
        $winner->save();
        $editor->setSlotField('seo', 'metaTitle', 'My input');
        try {
            $editor->save('explicit');
            self::fail('Explicit commands must surface a conflict.');
        } catch (SlotVersionConflictException $error) {
            self::assertSame('slot:seo', $error->source);
        }
        $editor->save();
        self::assertSame('stale', $editor->status);
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertSame('My input', $editor->dirtySlotValues['seo']['metaTitle']);
        self::assertSame('Another tab', $editor->slotValues['seo']['metaTitle']);
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
        $cancelled = clone $editor;
        $cancelled->discardUnsaved();
        self::assertSame('Another tab', $cancelled->form?->seo['title'] ?? null);
        self::assertFalse($cancelled->hasUnsavedChanges);
        $editor->save();
        self::assertSame('accepted', $editor->status);
        self::assertSame(3, $editor->form?->expectedVersion);
        self::assertSame('My input', $editor->form?->seo['title'] ?? null);
    }

    public function test_seo_paths_share_field_errors_but_only_the_slot_can_clear_text(): void
    {
        [, $rows, $ctx, $contexts] = $this->mountPageEditor();
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $slot = new SavePageSeoOperation($contexts, $this->conn(), $app->make(ContentSaveDraft::class));
        $actor = $this->makePrincipal();
        $metadata = new PageMetadataInput;
        foreach (['index' => '0', 'canonical' => "bad\0url", 'ogImageId' => 'invalid', 'robots' => true, 'unknown' => null] as $field => $value) {
            foreach ([
                fn (): array => $metadata->validate(['seo' => [$field => $value]]),
                fn (): array => $slot->execute($ctx, self::DOC_DELIVERY, 'ru', [$field => $value], 1, $actor),
            ] as $save) {
                try {
                    $save();
                    self::fail('Both endpoints must identify the rejected field.');
                } catch (ContentException $error) {
                    self::assertSame(422, $error->httpStatus);
                    self::assertSame([['field' => 'seo.'.$field, 'code' => 'invalid_seo']], $error->errors);
                }
            }
        }
        foreach (['title' => null, 'description' => null, 'ogTitle' => 'Open Graph', 'ogImageId' => '', 'robots' => str_repeat('r', 65)] as $field => $value) {
            try {
                $metadata->validate(['seo' => [$field => $value]]);
                self::fail('Slot-only input must remain invalid in page metadata.');
            } catch (ContentException $error) {
                self::assertSame('invalid_seo', $error->errorCode);
            }
        }
        self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
        $changes = ['title' => null, 'description' => '0', 'ogTitle' => 'Open Graph', 'ogImageId' => '', 'robots' => str_repeat('r', 65)];
        $saved = $slot->execute($ctx, self::DOC_DELIVERY, 'ru', $changes, 1, $actor);
        self::assertSame(2, $saved['version']);
        self::assertEquals($changes + ['index' => true], $saved['seo']);
    }

    public function test_independent_seo_replays_the_request_and_not_the_merged_document(): void
    {
        [, , $ctx, $contexts] = $this->mountPageEditor();
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $slot = new SavePageSeoOperation($contexts, $this->conn(), $app->make(ContentSaveDraft::class));
        $actor = $this->makePrincipal();
        $edit = ['title' => 'Once'];
        $first = $slot->execute($ctx, self::DOC_DELIVERY, 'ru', $edit, 1, $actor, 'once');
        self::assertEquals($first, $slot->execute($ctx, self::DOC_DELIVERY, 'ru', $edit, 1, $actor, 'once'));
        try {
            $slot->execute($ctx, self::DOC_DELIVERY, 'ru', $edit + ['index' => true], 1, $actor, 'once');
            self::fail('An explicit unchanged value is a different command.');
        } catch (ContentException $error) {
            self::assertSame('idempotency_conflict', $error->errorCode);
        }
        self::assertSame(2, $slot->readDraftSeo($ctx, self::DOC_DELIVERY, 'ru')['version']);

        $this->createAndSeal($ctx, self::DOC_PROMO, 'promo', NodeKind::Page, 'promo', 'Promo', [
            'parentId' => null, 'slug' => 'promo', 'seo' => ['index' => true], 'slots' => ['main' => []],
        ], 'promo');
        $this->conn()->table('cms_drafts')->where('document_id', self::DOC_PROMO)->delete();
        $first = $slot->execute($ctx, self::DOC_PROMO, 'ru', $edit, 0, $actor, 'resume');
        self::assertSame(true, $first['seo']['index']);
        self::assertEquals($first, $slot->execute($ctx, self::DOC_PROMO, 'ru', $edit, 0, $actor, 'resume'));
        self::assertSame(1, $slot->readDraftSeo($ctx, self::DOC_PROMO, 'ru')['version']);
    }

    public function test_seo_cannot_edit_the_discard_marker(): void
    {
        [$editor, , $ctx, $contexts] = $this->mountPageEditor();
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $slot = new SavePageSeoOperation($contexts, $this->conn(), $app->make(ContentSaveDraft::class));
        $editor->discardDraft();
        $draft = $this->conn()->table('cms_drafts')->where('document_id', self::DOC_DELIVERY);
        $before = $draft->first();
        self::assertSame(2, $before?->version);
        try {
            $slot->execute($ctx, self::DOC_DELIVERY, 'ru', ['title' => 'Ghost'], 2, $this->makePrincipal(), 'ghost');
            self::fail('The marker is not a writable draft.');
        } catch (SlotVersionConflictException $error) {
            self::assertSame(0, $error->actualVersion);
        }
        self::assertEquals($before, $draft->first());
        self::assertSame(0, $slot->readDraftSeo($ctx, self::DOC_DELIVERY, 'ru')['version']);
    }

    public function test_an_old_merged_seo_hash_fails_closed_and_only_pages_accept_seo(): void
    {
        [, , $ctx, $contexts] = $this->mountPageEditor();
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $save = $app->make(ContentSaveDraft::class);
        $slot = new SavePageSeoOperation($contexts, $this->conn(), $save);
        $actor = $this->makePrincipal();
        $edit = ['title' => 'Accepted'];
        $legacy = new DocumentDraftPatch(self::DOC_DELIVERY, 'ru', 1, 'legacy', ['seo' => $edit + ['index' => true]]);
        $save->saveDocument($ctx, $legacy, $actor);
        try {
            $slot->execute($ctx, self::DOC_DELIVERY, 'ru', $edit, 1, $actor, 'legacy');
            self::fail('The merged hash cannot prove which keys the client supplied.');
        } catch (ContentException $error) {
            self::assertSame('idempotency_conflict', $error->errorCode);
        }
        self::assertTrue($save->saveDocument($ctx, $legacy, $actor)->replayed);
        $slot->execute($ctx, self::DOC_DELIVERY, 'ru', $edit, 2, $actor, 'new');
        try {
            $save->saveDocument($ctx, new DocumentDraftPatch(self::DOC_DELIVERY, 'ru', 2, 'new', $legacy->patch), $actor);
            self::fail('A rolled back writer must not claim the new receipt.');
        } catch (ContentException $error) {
            self::assertSame('idempotency_conflict', $error->errorCode);
        }
        self::assertSame(3, $slot->readDraftSeo($ctx, self::DOC_DELIVERY, 'ru')['version']);

        (new DocumentManager($this->conn()))->create($ctx, 'menu', NodeKind::Menu, 'ru', 'menu', 'Menu', documentId: self::DOC_PROMO);
        $save->saveDocument($ctx, new DocumentDraftPatch(self::DOC_PROMO, 'ru', 0, 'menu', ['items' => []]), $actor);
        try {
            $slot->execute($ctx, self::DOC_PROMO, 'ru', $edit, 1, $actor, 'wrong-kind');
            self::fail('A menu has no PageBody.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
    }

    public function test_external_seo_errors_still_return_the_page_metadata_path(): void
    {
        [, $rows, $ctx, $contexts] = $this->mountPageEditor();
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $host = new SavePageDraftOperation($contexts, $app->make(ContentSaveDraft::class));
        $slot = new SavePageSeoOperation($contexts, $this->conn(), $app->make(ContentSaveDraft::class));
        $actor = $this->makePrincipal();
        $key = new DocumentKey($ctx, self::DOC_DELIVERY, 'ru');
        foreach (['title' => 255, 'description' => 2000] as $field => $limit) {
            $invalid = [$field => str_repeat('я', $limit + 1)];
            foreach ([
                fn (): array => $host->execute($ctx, $actor, self::DOC_DELIVERY, 'ru', 1, 'b1', 'title', [
                    ['op' => 'set_page_metadata', 'seo' => $invalid],
                ]),
                fn (): array => $slot->execute($ctx, self::DOC_DELIVERY, 'ru', $invalid, 1, $actor),
            ] as $save) {
                try {
                    $save();
                    self::fail('A long SEO value must fail outside the editor.');
                } catch (ContentException $error) {
                    self::assertSame(422, $error->httpStatus);
                    self::assertSame('invalid_seo', $error->errorCode);
                    self::assertSame('seo.'.$field, $error->errors[0]['field'] ?? null);
                }
                self::assertSame(1, $rows->readDraft($ctx, $key)?->version);
            }
        }
    }

    public function test_long_page_title_keeps_other_edits_until_corrected_or_cancelled(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $key = new DocumentKey($ctx, self::DOC_DELIVERY, 'ru');
        $invalid = str_repeat('я', 256);
        $valid = str_repeat('я', 255);
        $editor->setPageMetadata('title', $invalid);
        $editor->setPageMetadata('slug', 'pending');
        $editor->setSlotField('seo', 'metaDescription', 'Pending slot');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $count = $this->captureQueryCount(fn () => $editor->handleExternalSave(self::DOC_DELIVERY, 'ru'));
            self::assertLessThanOrEqual(7, $count);
            self::assertSame('field_error', $editor->status);
            self::assertSame([['field' => 'seo.title', 'code' => 'invalid_seo']], $editor->fieldErrors);
            self::assertSame($invalid, $editor->form?->seo['title'] ?? null);
            self::assertSame('pending', $editor->form->slug);
            self::assertSame('Pending slot', $editor->dirtySlotValues['seo']['metaDescription'] ?? null);
            self::assertTrue($editor->hasUnsavedChanges);
            self::assertSame(1, $rows->readDraft($ctx, $key)?->version);
        }
        $editor->setPageMetadata('slug', 'changed');
        self::assertSame('seo.title', $editor->fieldErrors[0]['field'] ?? null);
        $other = clone $editor;
        $other->fieldErrors[] = ['field' => 'slug', 'code' => 'invalid_slug'];
        $other->setPageMetadata('title', $valid);
        self::assertSame([['field' => 'slug', 'code' => 'invalid_slug']], $other->fieldErrors);
        $editor->setPageMetadata('title', $valid);
        self::assertNull($editor->fieldErrors);
        $retry = clone $editor;
        $count = $this->captureQueryCount(fn () => $editor->save());
        self::assertLessThanOrEqual(16, $count);
        self::assertSame('accepted', $editor->status);
        self::assertSame($valid, $editor->form?->seo['title'] ?? null);
        self::assertSame('Pending slot', $editor->form?->seo['description'] ?? null);
        self::assertSame(3, $rows->readDraft($ctx, $key)?->version);
        $count = $this->captureQueryCount(fn () => $retry->save());
        self::assertLessThanOrEqual(17, $count);
        self::assertSame('accepted', $retry->status);
        self::assertSame(3, $rows->readDraft($ctx, $key)->version);

        $editor->setPageMetadata('title', $invalid);
        $editor->save();
        self::assertSame('field_error', $editor->status);
        $count = $this->captureQueryCount(fn () => $editor->discardUnsaved());
        self::assertLessThanOrEqual(5, $count);
        self::assertSame($valid, $editor->form?->seo['title'] ?? null);
        self::assertNull($editor->fieldErrors);
        self::assertFalse($editor->hasUnsavedChanges);
        self::assertSame(3, $rows->readDraft($ctx, $key)->version);
    }

    public function test_invalid_slug_preserves_unsaved_fields_and_slot_until_corrected_or_cancelled(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $key = new DocumentKey($ctx, self::DOC_DELIVERY, 'ru');
        $editor->setPageMetadata('title', 'Changed title');
        $editor->setSlotField('seo', 'metaDescription', 'Pending slot');
        foreach (['bad/slug', str_repeat('a', 121)] as $invalid) {
            $editor->setPageMetadata('slug', $invalid);
            $editor->handleExternalSave(self::DOC_DELIVERY, 'ru');
            self::assertSame('field_error', $editor->status);
            self::assertSame('slug', $editor->fieldErrors[0]['field'] ?? null);
            self::assertSame('invalid_slug', $editor->fieldErrors[0]['code'] ?? null);
            self::assertSame($invalid, $editor->form?->slug);
            self::assertSame('Changed title', $editor->form?->seo['title'] ?? null);
            self::assertSame('Pending slot', $editor->dirtySlotValues['seo']['metaDescription'] ?? null);
            self::assertTrue($editor->hasUnsavedChanges);
            self::assertSame(1, $rows->readDraft($ctx, $key)?->version);
        }
        $editor->setPageMetadata('slug', 'fixed');
        self::assertNull($editor->fieldErrors);
        $editor->save();
        self::assertSame('accepted', $editor->status);
        self::assertSame(3, $rows->readDraft($ctx, $key)?->version);
        self::assertSame('Changed title', $editor->form?->seo['title'] ?? null);
        self::assertSame('Pending slot', $editor->form?->seo['description'] ?? null);

        $editor->setPageMetadata('slug', 'bad again');
        $editor->save();
        $editor->discardUnsaved();
        self::assertSame('fixed', $editor->form?->slug);
        self::assertNull($editor->fieldErrors);
        self::assertFalse($editor->hasUnsavedChanges);
    }

    public function test_adding_a_slot_to_an_accepted_host_command_is_not_a_replay(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $editor->setPageMetadata('slug', 'only-once');
        $retry = clone $editor;
        $editor->save();
        $retry->setSlotField('seo', 'canonicalUrl', '/added');
        try {
            $retry->save();
            self::fail('A replay must not write an extra slot.');
        } catch (ContentException $error) {
            self::assertSame('idempotency_conflict', $error->errorCode);
        }
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_page_and_slot_hydrate_the_same_version_even_if_another_tab_just_saved(): void
    {
        [$editor, , $ctx] = $this->mountPageEditor();
        $other = clone $editor;
        $other->setPageMetadata('title', 'Concurrent title');
        $other->save();
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        (new EditorSlotCoordinator($app->make(FormSlotCoordinator::class)))->hydrate($editor, $ctx);
        self::assertSame(1, $editor->slotVersions['seo']);
        self::assertSame('Initial SEO', $editor->slotValues['seo']['metaTitle']);
        $editor->setSlotField('seo', 'metaTitle', 'My input');
        $editor->save();
        self::assertSame('stale', $editor->status);
        self::assertSame('Concurrent title', $editor->slotValues['seo']['metaTitle']);
        self::assertSame('My input', $editor->dirtySlotValues['seo']['metaTitle']);
    }

    public function test_a_slot_can_correct_rejected_page_metadata_before_saving_other_edits(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $editor->setPageMetadata('title', str_repeat('я', 256));
        $editor->setPageMetadata('description', str_repeat('я', 2001));
        $editor->setPageMetadata('slug', 'also-pending');
        $editor->save();
        self::assertSame('field_error', $editor->status);
        $editor->setSlotField('seo', 'metaTitle', 'Corrected');
        $editor->setSlotField('seo', 'metaDescription', 'New description');
        $editor->save();
        self::assertSame('accepted', $editor->status);
        self::assertSame('Corrected', $editor->form?->seo['title'] ?? null);
        self::assertSame('New description', $editor->form?->seo['description'] ?? null);
        self::assertSame('also-pending', $editor->form->slug);
        self::assertSame(3, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_invalid_input_in_a_stale_tab_can_be_corrected_before_review(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $other = new EditPage;
        $other->mount(self::DOC_DELIVERY, 'ru');
        $other->setPageMetadata('title', 'Concurrent title');
        $other->save();

        $editor->setPageMetadata('title', str_repeat('я', 256));
        $editor->setPageMetadata('slug', 'invalid/path');
        $editor->save();
        self::assertSame('field_error', $editor->status);
        self::assertSame('slug', $editor->fieldErrors[0]['field'] ?? null);
        $editor->setPageMetadata('slug', 'corrected');
        $editor->save();
        self::assertSame('field_error', $editor->status);
        self::assertSame('seo.title', $editor->fieldErrors[0]['field'] ?? null);
        $editor->setPageMetadata('title', 'Corrected');
        $editor->save();
        self::assertSame('stale', $editor->status);
        self::assertNotEmpty($editor->conflictDetails['fields'] ?? []);
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_slot_alias_cannot_bypass_page_text_limits(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        foreach (['title' => 255, 'description' => 2000] as $field => $limit) {
            $alias = 'meta'.ucfirst($field);
            $editor->setSlotField('seo', $alias, 'First');
            $editor->setPageMetadata($field, str_repeat('я', $limit + 1));
            $editor->save();
            self::assertSame('field_error', $editor->status);
            self::assertSame([['field' => 'seo.'.$field, 'code' => 'invalid_seo']], $editor->fieldErrors);
            self::assertSame(str_repeat('я', $limit + 1), $editor->dirtySlotValues['seo'][$alias]);
            self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
            $editor->setPageMetadata($field, str_repeat('я', $limit));
            self::assertNull($editor->fieldErrors);
        }
        $editor->save();
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_replay_is_bound_to_the_original_editor_and_restore_epoch(): void
    {
        [$editor, $rows, $ctx, $contexts] = $this->mountPageEditor();
        $editor->setPageMetadata('slug', 'committed');
        $retry = clone $editor;
        $editor->save();
        $tenant = new ExecutionContext(
            $ctx->installationId, 'other', $ctx->isolationMode, new ScopeDimension('other', 'site', $ctx->scope->scopeId),
            $ctx->locale, $ctx->channel, $ctx->restoreEpoch, $ctx->appId,
        );
        foreach ([
            $tenant, $this->makeContext(installationId: self::DOC_PROMO), $this->makeContext(siteId: self::DOC_PROMO), $this->makeContext(epoch: str_repeat('b', 64)), $ctx,
        ] as $other) {
            $contexts->bind($other);
            $contexts->setPrincipal($other === $ctx ? $this->makePrincipal('other') : $this->makePrincipal());
            try {
                $retry->save();
                self::fail('A new context must not recover a receipt.');
            } catch (ContentException $error) {
                self::assertSame(404, $error->httpStatus);
            }
        }
        $contexts->setPrincipal($this->makePrincipal());
        $retry->locale = 'en';
        try {
            $retry->save();
            self::fail('A new locale must not recover a receipt.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
        $retry->locale = 'ru';
        $retry->save();
        self::assertTrue($retry->lastReceipt?->replayed);
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_a_lost_response_can_be_retried_from_the_original_editor_snapshot(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $editor->setPageMetadata('slug', 'only-once');
        $retry = clone $editor;
        $changed = clone $editor;
        $editor->save();
        $retry->save();
        self::assertSame('accepted', $retry->status);
        self::assertTrue($retry->lastReceipt?->replayed);
        self::assertSame($editor->lastReceipt?->operationKey, $retry->lastReceipt->operationKey);

        $changed->setPageMetadata('slug', 'different');
        try {
            $changed->save();
            self::fail('A key cannot accept a second payload.');
        } catch (ContentException $error) {
            self::assertSame('idempotency_conflict', $error->errorCode);
        }
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_lost_response_with_atomic_seo_slot_does_not_repeat_either_write(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $key = new DocumentKey($ctx, self::DOC_DELIVERY, 'ru');
        $editor->setPageMetadata('slug', 'once');
        $editor->setSlotField('seo', 'metaTitle', 'Saved once');
        $retry = clone $editor;
        $editor->save();
        $retry->save();
        self::assertSame('accepted', $retry->status);
        self::assertTrue($retry->lastReceipt?->replayed);
        self::assertSame(3, $editor->lastReceipt?->version);
        self::assertSame($editor->lastReceipt->documentHash, $retry->lastReceipt->documentHash);
        self::assertSame(3, $rows->readDraft($ctx, $key)?->version);
        self::assertSame('Saved once', $retry->form?->seo['title'] ?? null);

        $retry->setSlotField('seo', 'metaTitle', 'Only slot');
        $again = clone $retry;
        $retry->save();
        $again->save();
        self::assertSame('accepted', $again->status);
        self::assertSame(4, $rows->readDraft($ctx, $key)->version);
    }

    public function test_unknown_save_keeps_edits_queued_until_the_original_command_is_accepted(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $app->instance(SaveTransportHook::class, new class implements SaveTransportHook
        {
            public function shouldDropAfterWrite(ExecutionContext $scope, DraftPatch $patch, DraftReceipt $receipt): bool
            {
                return ! $receipt->replayed;
            }
        });
        $editor->setPageMetadata('slug', 'first');
        $editor->save('first-key');
        self::assertSame('unknown', $editor->status);
        $editor->setSlotField('seo', 'metaTitle', 'Queued title');
        $editor->setPageMetadata('slug', 'next');
        self::assertSame('unknown', $editor->status);
        $late = clone $editor;
        $editor->save();
        self::assertSame('changed', $editor->status);
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertSame('next', $editor->form?->slug);
        self::assertSame('Queued title', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame('first-key', $editor->lastReceipt?->operationKey);
        $stored = $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'));
        self::assertSame(2, $stored?->version);
        self::assertInstanceOf(PageBody::class, $stored->body);
        self::assertSame('first', $stored->body->slug);

        $late->setLocalField('deleted-block', 'title', 'Retain for recovery');
        $other = new EditPage;
        $other->mount(self::DOC_DELIVERY, 'ru');
        $other->setPageMetadata('slug', 'winner');
        $other->save();
        $late->save();
        $late->chooseConflict(0, 'current');
        $plan = $late->conflictDetails['plan']['key'] ?? null;
        self::assertIsString($plan);
        $late->confirmConflict($plan);
        self::assertCount(1, $late->pendingLocalEdits);
        self::assertSame('unplaced', $late->pendingLocalEdits[0]['kind']);
        self::assertSame('Retain for recovery', $late->pendingLocalEdits[0]['value']);
        self::assertTrue($late->hasUnsavedChanges);
        self::assertSame('next', $late->form?->slug);
        self::assertSame('Queued title', $late->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame(3, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_a_stale_host_prevents_slot_persistence_and_opens_comparison(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $this->openSlugConflict($editor);
        self::assertSame('stale', $editor->status);
        self::assertSame('stale_draft', $editor->conflictDetails['code'] ?? null);
        self::assertSame('Pending SEO', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        $stored = $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'));
        self::assertSame(2, $stored?->version);
        self::assertInstanceOf(PageBody::class, $stored->body);
        self::assertSame('winner', $stored->body->slug);

        $editor->chooseConflict(0, 'current');
        $reviewKey = $editor->conflictDetails['plan']['key'] ?? null;
        self::assertIsString($reviewKey);
        $editor->confirmConflict($reviewKey);
        self::assertSame('winner', $editor->form?->slug);
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertSame('Pending SEO', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame('Initial SEO', $editor->slotValues['seo']['metaTitle'] ?? null);
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
        $editor->save();
        self::assertSame('Pending SEO', $editor->form?->seo['title'] ?? null);
    }

    private function openSlugConflict(EditPage $editor): void
    {
        $other = new EditPage;
        $other->mount(self::DOC_DELIVERY, 'ru');
        $other->setPageMetadata('slug', 'winner');
        $other->save();

        $editor->setPageMetadata('slug', 'mine');
        $editor->setSlotField('seo', 'metaTitle', 'Pending SEO');
        $editor->save();
    }

    private function reviewSlug(EditPage $editor): string
    {
        $this->openSlugConflict($editor);
        $editor->hydrate();
        $editor->chooseConflict(0, 'mine');
        $key = $editor->conflictDetails['plan']['key'] ?? null;
        self::assertIsString($key);

        return $key;
    }

    public function test_conflict_confirmation_replays_only_the_reviewed_host_write(): void
    {
        [$editor, $rows, $ctx, $contexts] = $this->mountPageEditor();
        $key = $this->reviewSlug($editor);
        $retry = clone $editor;

        $confirmQueries = $this->captureQueryCount(fn () => $editor->confirmConflict($key));
        $contexts->bind($this->makeContext(epoch: str_repeat('b', 64)));
        try {
            $retry->confirmConflict($key);
            self::fail('A new restore epoch must not recover a conflict receipt.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
        $contexts->bind($ctx);
        $replayQueries = $this->captureQueryCount(fn () => $retry->confirmConflict($key));

        $stored = $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'));
        self::assertSame(3, $stored?->version);
        self::assertFalse($editor->lastReceipt?->replayed);
        self::assertTrue($retry->lastReceipt?->replayed);
        foreach ([$editor, $retry] as $tab) {
            self::assertSame($key, $tab->lastReceipt?->operationKey);
            self::assertSame($stored->canonicalHash(), $tab->lastReceipt->documentHash);
            self::assertSame('mine', $tab->form?->slug);
            self::assertSame('Initial SEO', $tab->slotValues['seo']['metaTitle'] ?? null);
            self::assertSame('Pending SEO', $tab->dirtySlotValues['seo']['metaTitle'] ?? null);
            self::assertTrue($tab->hasUnsavedChanges);
            self::assertNull($tab->conflictDetails);
        }
        // Compare and preview the locked row, then use the receipt from SaveDraft.
        self::assertLessThanOrEqual(14, $confirmQueries);
        self::assertLessThanOrEqual(11, $replayQueries);
    }

    public function test_another_change_invalidates_the_review_without_losing_input(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $key = $this->reviewSlug($editor);
        $beforeChoice = clone $editor;
        $other = new EditPage;
        $other->mount(self::DOC_DELIVERY, 'ru');
        $other->setPageMetadata('slug', 'latest');
        $other->save();

        $beforeChoice->chooseConflict(0, 'mine');
        self::assertSame([], $beforeChoice->conflictDetails['choices'] ?? null);
        $editor->confirmConflict($key);
        self::assertSame('impact_changed', $editor->conflictDetails['code'] ?? null);
        self::assertSame([], $editor->conflictDetails['choices'] ?? null);
        self::assertNull($editor->conflictDetails['plan']);
        self::assertSame('latest', $editor->conflictDetails['fields'][0]['current']['value'] ?? null);
        self::assertSame('mine', $editor->conflictDetails['fields'][0]['mine'] ?? null);
        $editor->chooseConflict(0, 'mine');
        try {
            $editor->confirmConflict($key);
            self::fail('An old review must not approve a new comparison.');
        } catch (ContentException $error) {
            self::assertSame('confirmation_required', $error->errorCode);
        }
        self::assertSame('Pending SEO', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame(3, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_conflict_rechecks_binding_and_revocation_after_locking(): void
    {
        $checker = new class implements AccessChecker
        {
            public bool $preview = true;

            public bool $read = true;

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return match ($action) {
                    'preview' => $this->preview,
                    'read' => $this->read,
                    default => true,
                };
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        [$editor, $rows, $ctx, $contexts] = $this->mountPageEditor($checker);
        $key = $this->reviewSlug($editor);

        $contexts->setPrincipal($this->makePrincipal('other'));
        try {
            $editor->confirmConflict($key);
            self::fail('Only the original editor can confirm the review.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }

        $contexts->setPrincipal($this->makePrincipal());
        DB::listen(static function (QueryExecuted $query) use ($checker): void {
            if ($query->connection->transactionLevel() > 0 && str_contains($query->sql, 'cms_drafts')
                && str_contains(strtolower($query->sql), 'for update')) {
                $checker->preview = false;
            }
        });
        try {
            $editor->confirmConflict($key);
            self::fail('A transaction must not rely on an earlier permission check.');
        } catch (ContentException $error) {
            self::assertSame(403, $error->httpStatus);
        }
        self::assertFalse($checker->preview);
        $checker->preview = true;
        $checker->read = false;
        try {
            $editor->hydrate();
            self::fail('A conflict cannot be shown with only preview permission.');
        } catch (ContentException $error) {
            self::assertSame(403, $error->httpStatus);
        }
        self::assertNull($editor->lastReceipt);
        self::assertSame('Pending SEO', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_disabled_slot_rejects_the_whole_save_from_an_open_tab(): void
    {
        [$editor, $rows, $ctx] = $this->mountPageEditor();
        $editor->setPageMetadata('slug', 'must-not-write');
        $editor->setSlotField('seo', 'metaTitle', 'Pending SEO');
        $app = $this->app ?? throw new \LogicException('App not initialized.');
        $app->instance(FormSlotCoordinator::class, new FormSlotCoordinator(new SlotRegistry, $app, new Dispatcher($app)));
        try {
            $editor->save();
            self::fail('A disabled slot must not be silently skipped.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
        self::assertSame('Pending SEO', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    #[TestWith(['discard'])]
    #[TestWith(['cancel'])]
    public function test_a_change_of_principal_after_hydration_cannot_cancel_another_editors_work(string $action): void
    {
        [$editor, $rows, $ctx, $contexts] = $this->mountPageEditor();
        $editor->setPageMetadata('slug', 'pending');
        $editor->setSlotField('seo', 'metaTitle', 'Pending SEO');
        $editor->hydrate();
        $contexts->setPrincipal($this->makePrincipal(self::DOC_PROMO));
        try {
            if ($action === 'discard') {
                $editor->discardDraft();
            } else {
                $editor->discardUnsaved();
            }
            self::fail('Neither cancellation may cross the editor binding.');
        } catch (ContentException $error) {
            self::assertSame(404, $error->httpStatus);
        }
        self::assertSame('pending', $editor->form?->slug);
        self::assertSame('Pending SEO', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    #[TestWith(['save'])]
    #[TestWith(['replay'])]
    #[TestWith(['discard'])]
    #[TestWith(['slot'])]
    #[TestWith(['slot-draft'])]
    public function test_editor_rechecks_write_after_waiting_for_a_row_lock(string $action): void
    {
        DB::statement('CREATE TABLE editor_grant AS SELECT true AS can_write');
        $checker = self::createStub(AccessChecker::class);
        $checker->method('allowed')->willReturnCallback(static function (Principal $p, string $entityKey, string $permission) use ($action): bool {
            if ($action === 'slot-draft') {
                return $entityKey !== 'seo.meta' || DB::table('editor_grant')->where('can_write', true)->exists();
            }
            if ($entityKey === 'seo.meta') {
                self::fail('Host write must be checked before invoking any slot.');
            }

            return $permission !== 'write' || DB::table('editor_grant')->where('can_write', true)->exists();
        });
        [$editor, $rows, $ctx] = $this->mountPageEditor($checker);
        if (! str_starts_with($action, 'slot')) {
            $editor->setPageMetadata('slug', 'pending');
        }
        if (str_starts_with($action, 'slot') || $action === 'discard') {
            $editor->setSlotField('seo', 'metaTitle', 'Pending SEO');
        }
        if ($action === 'replay') {
            (clone $editor)->save();
        }
        $form = $editor->form;
        $slots = $editor->dirtySlotValues;

        // A second backend revokes the grant only after observing this editor blocked on its lock.
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            use Tests\Support\TestEnvironment;
            $db = new PDO(TestEnvironment::pgDsn(), TestEnvironment::pgUser(), TestEnvironment::pgPassword());
            $db->exec("SET search_path TO $argv[1]");
            $db->beginTransaction();
            $db->query("SELECT 1 FROM $argv[2] FOR UPDATE");
            echo 'locked';
            $deadline = microtime(true) + 5;
            while (!$db->query("SELECT pg_backend_pid() = ANY(pg_blocking_pids($argv[3]))")->fetchColumn()) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Editor did not block on the expected row.');
                }
                usleep(10000);
            }
            $db->exec('UPDATE editor_grant SET can_write = false');
            $db->commit();
            PHP;
        $pid = DB::scalar('SELECT pg_backend_pid()');
        self::assertIsInt($pid);
        $table = $action === 'slot' ? 'cms_documents' : 'cms_drafts';
        $blocker = new Process([PHP_BINARY, '-r', $worker, $this->schemaName, $table, (string) $pid], dirname(__DIR__, 3));
        $blocker->start();
        try {
            self::assertTrue($blocker->waitUntil(static fn (string $type, string $output): bool => $output === 'locked'), $blocker->getErrorOutput());
            if ($action === 'discard') {
                $editor->discardDraft();
            } else {
                $editor->save();
            }
            self::fail('Revoked editors cannot write, discard or replay.');
        } catch (ContentException $error) {
            self::assertSame(403, $error->httpStatus);
        } catch (RuntimeException $error) {
            self::assertSame('slot-draft', $action);
            self::assertSame(403, $error->getCode());
        } finally {
            self::assertSame(0, $blocker->wait(), $blocker->getErrorOutput());
        }
        self::assertSame($form, $editor->form);
        self::assertSame($slots, $editor->dirtySlotValues);
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertNull($editor->lastReceipt);
        self::assertSame($action === 'replay' ? 2 : 1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_editor_rechecks_rights_and_binding_before_save(): void
    {
        $checker = new class implements AccessChecker
        {
            public bool $write = true;

            public bool $seo = true;

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return $entityKey === 'seo.meta' ? $this->seo : ($action !== 'write' || $this->write);
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        [$editor, $rows, $ctx, $contexts] = $this->mountPageEditor($checker);
        $editor->setPageMetadata('slug', 'must-not-write');
        $editor->setSlotField('seo', 'metaTitle', 'Pending SEO');
        $checker->seo = false;
        try {
            $editor->save();
            self::fail('Revoking slot access must roll back the host write.');
        } catch (RuntimeException $error) {
            self::assertSame(403, $error->getCode());
        }
        self::assertSame('must-not-write', $editor->form?->slug);
        self::assertSame('Pending SEO', $editor->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
        $checker->seo = true;
        $checker->write = false;
        try {
            $editor->save();
            self::fail('Write access was revoked.');
        } catch (ContentException $e) {
            self::assertSame(403, $e->httpStatus);
        }
        $checker->write = true;
        $contexts->bind(new ExecutionContext(
            $ctx->installationId, $ctx->tenantId, $ctx->isolationMode, $ctx->scope,
            $ctx->locale, $ctx->channel, $ctx->restoreEpoch, 'different-app',
        ));
        try {
            $editor->save();
            self::fail('An editor opened in a different app must not save.');
        } catch (ContentException $e) {
            self::assertSame(404, $e->httpStatus);
        }
        self::assertSame(1, $rows->readDraft($ctx, new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'))?->version);
    }

    public function test_edit_page_save_coordinates_host_and_seo_slot_cas_reload_and_rollback(): void
    {
        [$editPage, $rows, $ctx] = $this->mountPageEditor();
        $pageId = self::DOC_DELIVERY;
        $conn = $this->conn();
        self::assertNotNull($editPage->form);
        self::assertSame(1, $editPage->form->expectedVersion);
        self::assertSame(1, $editPage->slotVersions['seo'] ?? null);

        // (a) Simultaneous host + SEO slot edit inside one transaction.
        $editPage->setPageMetadata('slug', 'delivery-v2');
        $editPage->setSlotField('seo', 'metaTitle', 'Simultaneous SEO Title');
        $editPage->save();

        $draftA = $rows->readDraft($ctx, new DocumentKey($ctx, $pageId, 'ru'));
        self::assertNotNull($draftA);
        self::assertInstanceOf(PageBody::class, $draftA->body);
        self::assertSame(3, $draftA->version);
        self::assertSame('delivery-v2', $draftA->body->slug);
        self::assertSame('Simultaneous SEO Title', $draftA->body->seo['title'] ?? null);
        self::assertSame(0, $conn->table('seo_meta_revisions')->where('entity_type', 'content.document')->count());

        self::assertNotNull($editPage->form);
        self::assertSame(3, $editPage->form->expectedVersion);
        self::assertSame('delivery-v2', $editPage->form->slug);
        self::assertSame('Simultaneous SEO Title', $editPage->form->seo['title'] ?? null);
        self::assertSame(3, $editPage->slotVersions['seo'] ?? null);
        self::assertSame('Simultaneous SEO Title', $editPage->slotValues['seo']['metaTitle'] ?? null);
        self::assertSame([], $editPage->dirtySlotValues);
        self::assertFalse($editPage->hasUnsavedChanges);
        self::assertSame('accepted', $editPage->status);

        // (b) SEO-only edit followed by a host edit.
        $editPage->setSlotField('seo', 'metaDescription', 'SEO-only description');
        $editPage->save();

        $draftB1 = $rows->readDraft($ctx, new DocumentKey($ctx, $pageId, 'ru'));
        self::assertNotNull($draftB1);
        self::assertInstanceOf(PageBody::class, $draftB1->body);
        self::assertSame(4, $draftB1->version);
        self::assertSame('SEO-only description', $draftB1->body->seo['description'] ?? null);
        self::assertNotNull($editPage->form);
        self::assertSame(4, $editPage->form->expectedVersion);
        self::assertSame('SEO-only description', $editPage->form->seo['description'] ?? null);
        self::assertSame(4, $editPage->slotVersions['seo'] ?? null);
        self::assertSame('accepted', $editPage->status);
        self::assertFalse($editPage->hasUnsavedChanges);

        $editPage->setPageMetadata('slug', 'delivery-after-seo');
        $editPage->save();

        $draftB2 = $rows->readDraft($ctx, new DocumentKey($ctx, $pageId, 'ru'));
        self::assertNotNull($draftB2);
        self::assertInstanceOf(PageBody::class, $draftB2->body);
        self::assertSame(5, $draftB2->version);
        self::assertSame('delivery-after-seo', $draftB2->body->slug);
        self::assertSame('Simultaneous SEO Title', $draftB2->body->seo['title'] ?? null);
        self::assertSame('SEO-only description', $draftB2->body->seo['description'] ?? null);
        self::assertNotNull($editPage->form);
        self::assertSame(5, $editPage->form->expectedVersion);
        self::assertSame(5, $editPage->slotVersions['seo'] ?? null);

        // (c) Rollback on stale slot conflict restores in-memory form state and rolls back host write.
        $editPage->setPageMetadata('slug', 'delivery-rolled-back');
        $editPage->setSlotField('seo', 'metaTitle', 'Should Rollback');
        $editPage->slotVersions['seo'] = 1;
        $preRollbackBase = $editPage->draftBase;

        try {
            $editPage->save();
            self::fail('Expected SlotVersionConflictException (409) when slot version is stale.');
        } catch (SlotVersionConflictException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('slot:seo', $e->source);
        }

        $draftAfterRollback = $rows->readDraft($ctx, new DocumentKey($ctx, $pageId, 'ru'));
        self::assertNotNull($draftAfterRollback);
        self::assertInstanceOf(PageBody::class, $draftAfterRollback->body);
        self::assertSame(5, $draftAfterRollback->version);
        self::assertSame('delivery-after-seo', $draftAfterRollback->body->slug);

        self::assertNotNull($editPage->form);
        self::assertSame(5, $editPage->form->expectedVersion);
        self::assertSame('delivery-rolled-back', $editPage->form->slug);
        self::assertSame($preRollbackBase, $editPage->draftBase);
        self::assertSame('Should Rollback', $editPage->dirtySlotValues['seo']['metaTitle'] ?? null);
        self::assertTrue($editPage->hasUnsavedChanges);
        self::assertSame('changed', $editPage->status);
    }

    public function test_seo_meta_tab_slot_resolves_principal_from_auth_guard_when_not_bound_in_container(): void
    {
        $conn = $this->conn();
        $ctx = $this->makeContext();
        $app = $this->app ?? throw new \LogicException('App not initialized.');

        $app->offsetUnset(Principal::class);
        self::assertFalse($app->bound(Principal::class));

        $authPrincipal = $this->makePrincipal('01950000-0000-7000-8000-000000000077');
        $app->instance('auth', $this->makeAuthFactory($authPrincipal));

        $recorded = [];
        $checker = new class($authPrincipal->principalId(), $recorded) implements AccessChecker
        {
            /** @param list<array{principalId: string, entityKey: string, action: string}> $recorded */
            public function __construct(
                private readonly string $allowedPrincipalId,
                private array &$recorded,
            ) {}

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                $this->recorded[] = [
                    'principalId' => $p->principalId(),
                    'entityKey' => $entityKey,
                    'action' => $action,
                ];

                return $p->principalId() === $this->allowedPrincipalId
                    && in_array([$entityKey, $action], [['seo.meta', 'edit'], ['cms.document', 'write']], true);
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return $p->principalId() === $this->allowedPrincipalId;
            }
        };

        $seoRepo = new SeoMetaRepository($conn);
        $savePageSeo = new SavePageSeoOperation(new ContextStateHolder, $conn, ContentSaveDraft::forConnection($conn, $checker));
        $updateOp = new UpdateSeoMetaOperation($seoRepo, $checker, $savePageSeo);
        (new SeoServiceProvider($app))->register();
        $app->instance(SeoMetaRepository::class, $seoRepo);
        $app->instance(UpdateSeoMetaOperation::class, $updateOp);
        $app->instance(SavePageSeoOperation::class, $savePageSeo);
        $slotHandler = $app->make(SeoMetaTabSlot::class);

        // Prepare CMS document draft for content.document path.
        $pageId = self::DOC_PROMO;
        $this->createAndSeal($ctx, $pageId, 'promo', NodeKind::Page, 'promo', 'Promo', [
            'parentId' => null,
            'slug' => 'promo',
            'seo' => ['title' => 'Promo v1', 'index' => true],
            'slots' => ['main' => []],
        ], 'op-auth-seo-r1');
        $initialVersion = $savePageSeo->readDraftSeo($ctx, $pageId, 'ru')['version'];

        $connName = method_exists($conn, 'getName') ? $conn->getName() : null;
        $cmsCtx = new SlotContext(
            slotId: 'seo',
            entityType: 'content.document',
            entityId: $pageId,
            executionContext: $ctx,
            hostConnection: is_string($connName) ? $connName : null,
            locale: 'ru',
        );
        $slotHandler->persist($cmsCtx, ['metaTitle' => 'Promo Auth SEO'], $initialVersion);
        self::assertSame('Promo Auth SEO', $savePageSeo->readDraftSeo($ctx, $pageId, 'ru')['seo']['title'] ?? null);

        // Non-CMS entity path.
        $productId = '01950000-0000-7000-8000-000000009002';
        $nonCmsCtx = new SlotContext(
            slotId: 'seo',
            entityType: 'store.product',
            entityId: $productId,
            executionContext: $ctx,
            hostConnection: is_string($connName) ? $connName : null,
            locale: 'ru',
        );
        $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Product Auth SEO'], 0);
        self::assertSame('Product Auth SEO', $seoRepo->findDraft($ctx, 'store.product', $productId, 'ru')?->metaTitle);

        self::assertNotEmpty($recorded);
        foreach ($recorded as $check) {
            self::assertSame($authPrincipal->principalId(), $check['principalId']);
        }

        // Denied principal resolved from auth guard -> 403.
        $deniedPrincipal = $this->makePrincipal('01950000-0000-7000-8000-000000000088');
        $app->instance('auth', $this->makeAuthFactory($deniedPrincipal));
        $deniedCode = null;
        try {
            $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Denied'], 1);
        } catch (RuntimeException $e) {
            $deniedCode = $e->getCode();
        }
        self::assertSame(403, $deniedCode, 'Expected 403 when auth guard returns denied principal.');

        // Unauthenticated auth guard (null user) -> 403.
        $app->instance('auth', $this->makeAuthFactory(null));
        $unauthCode = null;
        try {
            $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Unauth'], 1);
        } catch (RuntimeException $e) {
            $unauthCode = $e->getCode();
        }
        self::assertSame(403, $unauthCode, 'Expected 403 when auth guard returns null.');
    }

    private function makeAuthFactory(?Principal $user): AuthFactory
    {
        $guard = self::createStub(Guard::class);
        $guard->method('user')->willReturn($user);
        $factory = self::createStub(AuthFactory::class);
        $factory->method('guard')->willReturn($guard);

        return $factory;
    }
}
