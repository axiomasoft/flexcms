<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\AdminKit\Events\EntityDeleted;
use FlexCMS\AdminKit\Foundation\FormSlotCoordinator;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\RevisionRequest;
use FlexCMS\Content\Editing\SaveDraft as EditingSaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Content\Filament\PageEditorPage;
use FlexCMS\Content\Operations\SavePageSeoOperation;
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
use FlexCMS\Seo\Admin\SeoMetaTabSlot;
use FlexCMS\Seo\Admin\SeoOverviewPage;
use FlexCMS\Seo\Admin\SeoPanelContribution;
use FlexCMS\Seo\Operations\ManageSeoRedirectOperation;
use FlexCMS\Seo\Operations\UpdateSeoMetaOperation;
use FlexCMS\Seo\Repositories\SeoMetaRepository;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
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
}
