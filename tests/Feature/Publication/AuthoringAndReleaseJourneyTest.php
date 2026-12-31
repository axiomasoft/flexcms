<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\DocumentDraftPatch;
use FlexCMS\Content\Editing\RevisionRequest;
use FlexCMS\Content\Editing\SaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Operations\Invocation\Data\OperationContext;
use FlexCMS\Operations\Invocation\LocalOperationExecutor;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Http\V1\PageMapper;
use FlexCMS\Publication\Http\V1\ReadPage;
use FlexCMS\Publication\Internal\ReleaseRows;
use FlexCMS\Publication\Queries\ResolvePage;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Publication\Seo\RobotsGenerator;
use FlexCMS\Publication\Seo\SitemapGenerator;
use Illuminate\Database\QueryException;

/**
 * Full end-to-end J02 journey test backed by golden vector `document-and-release.json`.
 */
final class AuthoringAndReleaseJourneyTest extends PublicationTestCase
{
    public function test_j02_draft_revision_release_routes_and_negative_controls(): void
    {
        $vector = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/document-and-release.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $docVec = $vector['document'];
        $ctx = $this->makeContext($docVec['installationId'], $docVec['siteId'], $docVec['locale']);
        $principal = $this->makePrincipal();
        $conn = $this->conn();

        // Record an unpublished media placement matching the golden vector
        $placements = new PlacementRepository($conn);
        $placementId = $placements->recordPlacement($ctx, self::FILE_ID, 1, 'cms.page', $docVec['documentId'], 'hero');

        // Step 2: Create document & save draft d1 -> d2 preserving unknown field, null, false, 0, []
        $manager = new DocumentManager($conn);
        $created = $manager->create($ctx, $docVec['handle'], NodeKind::Page, $docVec['locale'], $docVec['slug'], 'Доставка', seoMeta: $docVec['seo'], documentId: $docVec['documentId']);
        $docId = (string) $created['documentId'];

        $saver = new SaveDraft($conn);
        $d1 = $saver->handle($ctx, new DocumentDraftPatch($docId, 'ru', 0, 'j02-d1', [
            'slug' => $docVec['slug'],
            'seo' => $docVec['seo'],
            'unknownPreservedField' => $docVec['unknownPreservedField'],
            'explicitNull' => $docVec['explicitNull'],
            'explicitFalse' => $docVec['explicitFalse'],
            'explicitZero' => $docVec['explicitZero'],
            'explicitEmptyList' => $docVec['explicitEmptyList'],
            'slots' => $docVec['slots'],
        ]), $principal);
        self::assertSame(1, $d1->version);

        $patch2 = new DocumentDraftPatch($docId, 'ru', 1, 'j02-d2', [
            'seo' => ['title' => 'Как получить заказ', 'index' => true],
        ]);
        $d2 = $saver->handle($ctx, $patch2, $principal);
        self::assertSame(2, $d2->version);
        self::assertSame('keep-me', $d2->document['unknownPreservedField']);
        self::assertNull($d2->document['explicitNull']);
        self::assertFalse($d2->document['explicitFalse']);
        self::assertSame(0, $d2->document['explicitZero']);
        self::assertSame([], $d2->document['explicitEmptyList']);

        // Step 3: Exact replay of d2 returns version = 2 without incrementing
        $replay = $saver->handle($ctx, $patch2, $principal);
        self::assertSame(2, $replay->version);
        self::assertTrue($replay->replayed);

        // Step 4: Seal r1 and release release_no = 1 (with placement confirmation, audit, outbox)
        $sealer = new SealRevision($conn);
        $r1 = $sealer->handle($ctx, new RevisionRequest($docId, 'ru', $d2->version, 'draft'), null, $principal);
        $rel1 = $this->publishDocs(
            ctx: $ctx,
            releaseNo: 1,
            baseReleaseNo: null,
            documents: [$docId => ['ru' => ['revision' => $r1['revision'], 'document' => $d2->document, 'kind' => 'page', 'slug' => 'delivery', 'seo' => $docVec['seo']]]],
            operationKey: 'pub-rel-0001',
            placements: [$placementId],
        );
        self::assertSame(1, $rel1->releaseNo);
        self::assertTrue($placements->isPlacementActive($ctx->installationId, $ctx->scope->scopeId, $placementId, self::FILE_ID, 1));
        self::assertCount(1, $this->auditEntries);
        self::assertCount(1, $this->outboxEnvelopes);
        self::assertSame('publication.released', $this->outboxEnvelopes[0]->eventType);
        self::assertSame(1, $this->outboxEnvelopes[0]->schemaVersion);

        // Step 5: Create d3 ("Обновление"), seal r2; verify readers still see r1 BEFORE PublishRelease
        $d3 = $saver->handle($ctx, new DocumentDraftPatch($docId, 'ru', 2, 'j02-d3', [
            'seo' => ['title' => 'Обновление', 'index' => true],
        ]), $principal);
        $r2 = $sealer->handle($ctx, new RevisionRequest($docId, 'ru', $d3->version, 'draft'), null, $principal);

        $allow = new class implements AccessChecker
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
        $opCtx = OperationContext::localFastRead($principal, $ctx->scope, 'ru', 'web');
        $resolver = new ResolvePage(new ReleaseRows($conn), accessChecker: $allow);
        $readPage = new ReadPage($resolver, new PageMapper, new LocalOperationExecutor($allow));

        $before = $resolver->handle($ctx, $principal, new PageRequest('/delivery', 'shop.test'));
        self::assertSame(1, $before->releaseNo);
        self::assertSame('Как получить заказ', $before->seo['title']);

        // Publish release_no = 2 with lost outbox event
        $this->dropOutbox = true;
        $rel2 = $this->publishDocs(
            ctx: $ctx,
            releaseNo: 2,
            baseReleaseNo: 1,
            documents: [$docId => ['ru' => ['revision' => $r2['revision'], 'document' => $d3->document, 'kind' => 'page', 'slug' => 'delivery', 'seo' => ['title' => 'Обновление', 'index' => true]]]],
            operationKey: 'pub-rel-0002',
        );
        self::assertSame(2, $rel2->releaseNo);

        // Step 6: 100 consecutive origin reads see release_no = 2 despite lost outbox message
        for ($i = 0; $i < 100; $i++) {
            $v = $resolver->handle($ctx, $principal, new PageRequest('/delivery', 'shop.test'));
            self::assertSame(2, $v->releaseNo);
            self::assertSame('Обновление', $v->seo['title']);
        }
        $httpV1 = $readPage->handle($ctx, $opCtx, new PageRequest('/delivery', 'shop.test'));
        self::assertSame(200, $httpV1->getStatusCode());
        $payload = json_decode((string) $httpV1->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $payload['releaseNo']);

        // Step 7: Add 301 redirect /old-delivery -> /delivery and publish release_no = 3
        $rel3 = $this->publishDocs(
            ctx: $ctx,
            releaseNo: 3,
            baseReleaseNo: 2,
            documents: [$docId => ['ru' => ['revision' => $r2['revision'], 'document' => $d3->document, 'kind' => 'page', 'slug' => 'delivery', 'seo' => ['title' => 'Обновление', 'index' => true]]]],
            operationKey: 'pub-rel-0003',
            routeContributions: [
                new RouteContribution('ru', '/old-delivery', 'cms.content', $docId, kind: 'redirect', indexable: false, redirectToPath: '/delivery'),
            ],
        );
        self::assertSame(3, $rel3->releaseNo);

        $redir = $resolver->handle($ctx, $principal, new PageRequest('/old-delivery', 'shop.test'));
        self::assertSame(301, $redir->status);
        self::assertSame('https://shop.test/delivery', $redir->location);

        // SEO generators reflect canonical indexable routes only (not redirect /old-delivery)
        $releaseRows = new ReleaseRows($conn);
        $sitemap = (new SitemapGenerator($releaseRows))->generate($ctx);
        self::assertStringContainsString('https://shop.test/delivery', $sitemap);
        self::assertStringNotContainsString('/old-delivery', $sitemap);

        $robots = (new RobotsGenerator($releaseRows))->generate($ctx);
        self::assertStringContainsString('Sitemap: https://shop.test/sitemap.xml', $robots);

        // Negative controls: PathTooLong & CrossLocaleCollision
        try {
            CompileRoutes::normalizeRequestPath('/'.str_repeat('x', 1536));
            self::fail('Expected path_too_long');
        } catch (PublicationException $e) {
            self::assertSame('path_too_long', $e->errorCode);
        }

        try {
            $conn->statement(
                'INSERT INTO pub_routes (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
                 VALUES (?, ?, ?, 3, ?, ?, ?, ?, true)',
                [$ctx->installationId, $ctx->scope->scopeId, 'en', '/delivery', 'cms.content', $docId, 'canonical'],
            );
            self::fail('Expected pub_routes_external_uq violation.');
        } catch (QueryException $e) {
            self::assertSame('23505', $e->getCode());
        }
    }
}
