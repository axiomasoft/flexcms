<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\Search\PublishedPageSearch;
use App\Composition\Search\PublishedSearchServiceProvider;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishedSearchDocument;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\RouteEntry;
use Flex\Publication\Events\IndexPublishedPagesConsumer;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Search\PublishedPageSearchProjector;
use Flex\Publication\Search\PublishedPageSearchService;
use Flex\Search\Data\ScopedSearchDocument;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class PublishedPageSearchTest extends TestCase
{
    public function test_bridge_requires_both_publication_and_search(): void
    {
        foreach (Edition::cases() as $edition) {
            self::assertNotContains(PublishedSearchServiceProvider::class, Compositions::providersFor($edition));
            $enabled = Compositions::providersFor($edition, Capability::Search, Capability::Search);
            self::assertSame(
                $edition === Edition::PlatformCore ? 0 : 1,
                count(array_keys($enabled, PublishedSearchServiceProvider::class, true)),
            );
        }
    }

    public function test_search_uses_owner_identity_and_visibility_even_when_payload_contains_colliding_keys(): void
    {
        foreach (PublishedSearchDocument::ALLOWED_VISIBILITIES as $visibility) {
            $page = new PublishedSearchDocument('a:ru', 'site-a', 'ru', $visibility, [
                'id' => 'other',
                'locale' => 'en',
                'scope_id' => 'site-b',
                'visibility' => 'public',
                'title' => 'Главная',
                'releaseNo' => 42,
            ]);
            $document = PublishedPageSearch::document($page);
            self::assertInstanceOf(ScopedSearchDocument::class, $document);
            self::assertSame($page->toArray(), $document->toArray());
        }
    }

    public function test_projector_reads_revisions_in_one_batch_for_1_and_100_pages(): void
    {
        $ctx = $this->makeContext();
        foreach ([1, 100] as $count) {
            $documents = [];
            $routes = [];
            $routeRows = [];
            $revisions = [];
            for ($i = 1; $i <= $count; $i++) {
                $nodeId = "page-{$i}";
                $path = $i === 1 ? '/' : "/page-{$i}";
                $documents[$nodeId] = ['ru' => 1];
                $routes[] = new RouteEntry(siteId: $ctx->scope->scopeId, locale: 'ru', normalizedPath: $path, owner: 'cms.content', target: $nodeId, kind: 'canonical', indexable: true, releaseNo: 1);
                $routeRows[] = ['kind' => 'canonical', 'indexable' => true, 'locale' => 'ru', 'target' => $nodeId, 'normalized_path' => $path];
                $revisions[$nodeId]['ru'] = $this->makePageRevision($ctx, $nodeId, "page-{$i}", "Title {$i}");
            }

            $manifest = Manifest::create(
                installationId: $ctx->installationId,
                siteId: $ctx->scope->scopeId,
                locale: 'ru',
                releaseNo: 1,
                baseReleaseNo: null,
                release: 'r1',
                theme: 'agency',
                documents: $documents,
                routes: $routes,
                canonicalDomain: 'example.test',
                supportedLocales: ['ru'],
            );

            $releases = self::createStub(ReleaseRepository::class);
            $releases->method('listRoutesForRelease')->willReturn($routeRows);

            $docs = $this->createMock(DocumentRepository::class);
            $docs->expects(self::never())->method('read');
            $docs->expects(self::once())->method('readMany')->willReturn($revisions);

            $projected = (new PublishedPageSearchProjector($releases, $docs))->projectManifest($ctx, $manifest);
            self::assertCount($count, $projected);
            self::assertSame('Title 1', $projected[0]->payload['title']);
        }
    }

    public function test_projector_propagates_corrupt_revision_and_consumer_keeps_previous_index(): void
    {
        $ctx = $this->makeContext();
        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: 'ru',
            releaseNo: 2,
            baseReleaseNo: 1,
            release: 'r1',
            theme: 'agency',
            documents: ['good' => ['ru' => 1], 'broken' => ['ru' => 1]],
            routes: [
                new RouteEntry(siteId: $ctx->scope->scopeId, locale: 'ru', normalizedPath: '/good', owner: 'cms.content', target: 'good', kind: 'canonical', indexable: true, releaseNo: 2),
                new RouteEntry(siteId: $ctx->scope->scopeId, locale: 'ru', normalizedPath: '/broken', owner: 'cms.content', target: 'broken', kind: 'canonical', indexable: true, releaseNo: 2),
            ],
            canonicalDomain: 'example.test',
            supportedLocales: ['ru'],
        );

        $releases = self::createStub(ReleaseRepository::class);
        $releases->method('head')->willReturn(new ReleaseRef($ctx->installationId, $ctx->scope->scopeId, 2, $manifest->manifestHash));
        $releases->method('load')->willReturn($manifest);
        $releases->method('listRoutesForRelease')->willReturn([
            ['kind' => 'canonical', 'indexable' => true, 'locale' => 'ru', 'target' => 'good', 'normalized_path' => '/good'],
            ['kind' => 'canonical', 'indexable' => true, 'locale' => 'ru', 'target' => 'broken', 'normalized_path' => '/broken'],
        ]);

        $brokenDocs = self::createStub(DocumentRepository::class);
        $brokenDocs->method('read')->willThrowException(new ContentException('corrupt_revision', 500, 'Corrupt revision payload.'));
        $brokenDocs->method('readMany')->willThrowException(new ContentException('corrupt_revision', 500, 'Corrupt revision payload.'));

        $store = [];
        $cacheKey = PublishedPageSearchService::indexCacheKey($ctx, 2, 'ru');
        $store[$cacheKey] = ['releaseNo' => 1, 'manifestHash' => 'prev', 'documents' => [['id' => 'old:ru']]];
        $cache = self::createStub(PageCache::class);
        $cache->method('put')->willReturnCallback(static function (string $key, array $value) use (&$store): bool {
            $store[$key] = $value;

            return true;
        });

        $event = new PublicationReleased(
            previousReleaseNo: 1,
            releaseNo: 2,
            manifestHash: $manifest->manifestHash,
            restoreEpoch: $ctx->restoreEpoch,
        );

        try {
            (new IndexPublishedPagesConsumer($releases, new PublishedPageSearchProjector($releases, $brokenDocs), $cache))->handle($ctx, $event);
            self::fail('Expected corrupt_revision exception to propagate.');
        } catch (ContentException $e) {
            self::assertSame('corrupt_revision', $e->errorCode);
        }
        self::assertSame('prev', $store[$cacheKey]['manifestHash']);

        // After fixing the revision, indexing succeeds and writes both pages.
        $fixedDocs = self::createStub(DocumentRepository::class);
        $fixedDocs->method('readMany')->willReturn([
            'good' => ['ru' => $this->makePageRevision($ctx, 'good', 'good', 'Good')],
            'broken' => ['ru' => $this->makePageRevision($ctx, 'broken', 'broken', 'Fixed')],
        ]);
        (new IndexPublishedPagesConsumer($releases, new PublishedPageSearchProjector($releases, $fixedDocs), $cache))->handle($ctx, $event);
        self::assertSame($manifest->manifestHash, $store[$cacheKey]['manifestHash']);
        $indexedDocs = $store[$cacheKey]['documents'];
        self::assertIsArray($indexedDocs);
        self::assertCount(2, $indexedDocs);
    }

    private function makeContext(): ExecutionContext
    {
        $tenantId = '01950000-0000-7000-8000-000000000010';

        return new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    private function makePageRevision(ExecutionContext $ctx, string $nodeId, string $slug, string $title): Revision
    {
        return new Revision(
            key: new RevisionKey(new DocumentKey($ctx, $nodeId, 'ru'), 1),
            format: 2,
            schemaVersion: 1,
            kind: NodeKind::Page,
            body: new PageBody(parentId: null, slug: $slug, seo: ['title' => $title, 'index' => true], slots: []),
            authorId: '01950000-0000-7000-8000-000000000099',
            source: 'test',
            documentHash: str_repeat('c', 64),
            createdAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
    }
}
