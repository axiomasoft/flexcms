<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\AdminKit\Events\EntityDeleted;
use FlexCMS\AdminKit\Foundation\FormSlotCoordinator;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\DocumentDraftPatch;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Editing\PageMetadataInput;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Editing\RevisionRequest;
use FlexCMS\Content\Editing\SaveDraft as EditingSaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Content\Editing\SharedSections;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Filament\PageEditorPage;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Operations\SavePageSeoOperation;
use FlexCMS\Content\Preview\BlockPreviewRegistry;
use FlexCMS\Content\SaveDraft as ContentSaveDraft;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Data\SlotContext;
use FlexCMS\Panels\Exceptions\SlotVersionConflictException;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexCMS\Panels\Registries\SlotRegistry;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Internal\ReleaseRows;
use FlexCMS\Publication\Operations\UpsertRedirectOperation;
use FlexCMS\Publication\Queries\ResolvePage;
use FlexCMS\Publication\Redirects\RedirectManager;
use FlexCMS\Publication\Redirects\RedirectRepository;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseAssets;
use FlexCMS\Seo\Admin\SeoMetaTabSlot;
use FlexCMS\Seo\Admin\SeoOverviewPage;
use FlexCMS\Seo\Admin\SeoPanelContribution;
use FlexCMS\Seo\Operations\ManageSeoRedirectOperation;
use FlexCMS\Seo\Operations\UpdateSeoMetaOperation;
use FlexCMS\Seo\Repositories\SeoMetaRepository;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Tests\Feature\Publication\PublicationTestCase;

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

        $groupIds = array_map(static fn ($g): string => $g->id, $nav->groups('admin'));
        self::assertSame('content', $groupIds[0]);
        self::assertSame('seo', $groupIds[1]);
        self::assertFalse(SeoOverviewPage::shouldRegisterNavigation());
        self::assertCount(1, $panelRegistry->slotsFor(SeoMetaTabSlot::HOST_REGION, 'admin'));

        $resolver = new ResolvePage(
            releases: new ReleaseRows($conn),
            revisionLoader: static function (ExecutionContext $scope, string $docId, string $locale, int $revision) use ($conn): ?array {
                $raw = $conn->table('cms_revisions')
                    ->where('installation_id', $scope->installationId)
                    ->where('site_id', $scope->scope->scopeId)
                    ->where('document_id', strtolower($docId))
                    ->where('locale', $locale)
                    ->where('revision', $revision)
                    ->value('document');
                if (! is_string($raw)) {
                    return null;
                }
                $decoded = json_decode($raw, true);

                /** @var array<string, mixed>|null $result */
                $result = is_array($decoded) ? $decoded : null;

                return $result;
            },
        );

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
        $savePageSeo = new SavePageSeoOperation($conn, new EditingSaveDraft($conn));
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
        $updateOp = new UpdateSeoMetaOperation($seoRepo, $savePageSeo, $allowAll);
        $slotHandler = new SeoMetaTabSlot($seoRepo, $updateOp, $savePageSeo);
        $slots->registerHandler(SeoMetaTabSlot::SLOT_ID, $slotHandler);

        $events = new Dispatcher($app);
        $events->listen(EntityDeleted::class, static function (EntityDeleted $event) use ($seoRepo): void {
            $seoRepo->deleteForEntity($event->executionContext, $event->entityType, $event->entityId, $event->locale);
        });
        $coordinator = new FormSlotCoordinator($slots, $app, $events);
        $app->instance(FormSlotCoordinator::class, $coordinator);
        $app->instance(Principal::class, $this->makePrincipal());

        $editorPage = new PageEditorPage;
        $editorPage->nodeId = $pageId;
        $editorPage->locale = 'ru';
        $hydrated = $editorPage->hydrateSlots($ctx);
        self::assertSame('Live Title v1', $hydrated['states']['seo']->data['metaTitle'] ?? null);
        $draftVersion = $hydrated['states']['seo']->version;

        $editorPage->persistDraftWithSlots(
            connection: $conn,
            ctx: $ctx,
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
        $sealer = new SealRevision($conn, new CollectReferences);
        $r2 = $sealer->handle($ctx, new RevisionRequest($pageId, 'ru', $draftSeo['version'], 'draft'), null, $this->makePrincipal());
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
            new UpsertRedirectOperation(new RedirectManager(new RedirectRepository($conn))),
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
        $deniedOp = new UpdateSeoMetaOperation($seoRepo, $savePageSeo, $denyAll);
        try {
            $deniedOp->handle($ctx, 'store.product', $productId, 'ru', ['metaTitle' => 'Nope'], 0, $this->makePrincipal());
            self::fail('Expected 403 permission denial.');
        } catch (RuntimeException $e) {
            self::assertSame(403, $e->getCode());
        }
    }

    public function test_edit_page_save_coordinates_host_and_seo_slot_cas_reload_and_rollback(): void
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
        $mapper = new PageDraftMapper($blockRegistry, $resolveField, previewRegistry: $previewRegistry);
        $validator = new ValidateDocument($blockRegistry, $resolveField);
        $authorizer = new ContentAuthorizer;
        $rows = new DocumentRows($conn);
        $sharedSections = new SharedSections($rows, $authorizer);
        $hostSaveDraft = new ContentSaveDraft($rows, $validator, $mapper, $blockRegistry, $authorizer, new CollectReferences);

        $slots = new SlotRegistry;
        (new PanelContributionRegistry(navigation: NavigationRegistry::withCoreGroups(), slots: $slots))
            ->register(SeoPanelContribution::contribution());
        $seoRepo = new SeoMetaRepository($conn);
        $savePageSeo = new SavePageSeoOperation($conn, new EditingSaveDraft($conn));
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
        $slotHandler = new SeoMetaTabSlot($seoRepo, new UpdateSeoMetaOperation($seoRepo, $savePageSeo, $allowAll), $savePageSeo);
        $slots->registerHandler(SeoMetaTabSlot::SLOT_ID, $slotHandler);
        $coordinator = new FormSlotCoordinator($slots, $app, new Dispatcher($app));

        $app->instance('request', Request::create('/admin/pages'));
        $app->instance('encrypter', new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $app->instance('auth', $this->makeAuthFactory($principal));
        Facade::clearResolvedInstance('auth');
        $app->instance(PageMetadataInput::class, new PageMetadataInput(static fn (string $slug): string => $slug));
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

        $pageId = self::DOC_DELIVERY;
        (new DocumentManager($conn))->create($ctx, 'delivery', NodeKind::Page, 'ru', 'delivery', 'Delivery', documentId: $pageId);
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
        (new EditingSaveDraft($conn))->handle(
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
        Facade::clearResolvedInstance('auth');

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
        $savePageSeo = new SavePageSeoOperation($conn, new EditingSaveDraft($conn, $checker));
        $updateOp = new UpdateSeoMetaOperation($seoRepo, $savePageSeo, $checker);
        $slotHandler = new SeoMetaTabSlot($seoRepo, $updateOp, $savePageSeo);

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
        Facade::clearResolvedInstance('auth');
        $deniedCode = null;
        try {
            $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Denied'], 1);
        } catch (RuntimeException $e) {
            $deniedCode = $e->getCode();
        }
        self::assertSame(403, $deniedCode, 'Expected 403 when auth guard returns denied principal.');

        // Unauthenticated auth guard (null user) -> 403.
        $app->instance('auth', $this->makeAuthFactory(null));
        Facade::clearResolvedInstance('auth');
        $unauthCode = null;
        try {
            $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Unauth'], 1);
        } catch (RuntimeException $e) {
            $unauthCode = $e->getCode();
        }
        self::assertSame(403, $unauthCode, 'Expected 403 when auth guard returns null.');
    }

    private function makeAuthFactory(?Principal $user): object
    {
        return new class($user)
        {
            public function __construct(private readonly ?Principal $user) {}

            public function guard(?string $name = null): object
            {
                return new class($this->user)
                {
                    public function __construct(private readonly ?Principal $user) {}

                    public function user(): ?Principal
                    {
                        return $this->user;
                    }
                };
            }
        };
    }
}
