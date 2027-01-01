<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\SaveDraft;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Media\Usage\PlacementRepository;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\RouteContribution;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Http\V1\PageMapper;
use Flex\Publication\Http\V1\ReadPage;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Publication\Seo\RobotsGenerator;
use Flex\Publication\Seo\SitemapGenerator;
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
        $saver = SaveDraft::forConnection($conn, $allowAll);
        $d1 = $saver->saveDocument($ctx, new DocumentDraftPatch($docId, 'ru', 0, 'j02-d1', [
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
        $d2 = $saver->saveDocument($ctx, $patch2, $principal);
        self::assertSame(2, $d2->version);
        self::assertSame('keep-me', $d2->document['unknownPreservedField']);
        self::assertNull($d2->document['explicitNull']);
        self::assertFalse($d2->document['explicitFalse']);
        self::assertSame(0, $d2->document['explicitZero']);
        self::assertSame([], $d2->document['explicitEmptyList']);

        // Step 3: Exact replay of d2 returns version = 2 without incrementing
        $replay = $saver->saveDocument($ctx, $patch2, $principal);
        self::assertSame(2, $replay->version);
        self::assertTrue($replay->replayed);

        // Step 4: Seal r1 and release release_no = 1 (with audit and outbox)
        $sealer = SealRevision::forConnection($conn, $allowAll);
        $r1 = $sealer->sealDocument($ctx, new RevisionRequest($docId, 'ru', $d2->version, 'draft'), $principal);
        $documents = [$docId => ['ru' => ['revision' => $r1['revision'], 'document' => $d2->document, 'kind' => 'page', 'slug' => 'delivery', 'seo' => $docVec['seo']]]];
        // No image in the document. An unrelated ID is not a verified placement.
        try {
            $this->publishDocs($ctx, 1, null, $documents, 'pub-rel-0001', [$placementId]);
            self::fail('Cannot publish an unverified placement ID.');
        } catch (PublicationException $error) {
            self::assertSame('grant_changed', $error->errorCode);
        }
        self::assertFalse($placements->isPlacementActive($ctx->installationId, $ctx->scope->scopeId, $placementId, self::FILE_ID, 1));
        self::assertSame(0, $conn->table('pub_releases')->count());
        self::assertSame([], $this->auditEntries);
        self::assertSame(0, count($this->outboxEnvelopes));

        $rel1 = $this->publishDocs($ctx, 1, null, $documents, 'pub-rel-0001');
        self::assertSame(1, $rel1->releaseNo);
        self::assertCount(1, $this->auditEntries);
        self::assertCount(1, $this->outboxEnvelopes);
        self::assertSame('publication.released', $this->outboxEnvelopes[0]->eventType);
        self::assertSame(1, $this->outboxEnvelopes[0]->schemaVersion);

        // Step 5: Create d3 ("Обновление"), seal r2; verify readers still see r1 BEFORE PublishRelease
        $d3 = $saver->saveDocument($ctx, new DocumentDraftPatch($docId, 'ru', 2, 'j02-d3', [
            'seo' => ['title' => 'Обновление', 'index' => true],
        ]), $principal);
        $r2 = $sealer->sealDocument($ctx, new RevisionRequest($docId, 'ru', $d3->version, 'draft'), $principal);

        $allow = $allowAll;
        $opCtx = OperationContext::localFastRead($principal, $ctx->scope, 'ru', 'web');
        $resolver = $this->makeResolver($conn, new PublicationAuthorizer($allow));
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
