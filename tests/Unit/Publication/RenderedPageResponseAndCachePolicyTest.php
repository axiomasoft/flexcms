<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Data\AccessDecision;
use Flex\Access\GuestPrincipal;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Publication\Cache\CachePolicyRegistry;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Contracts\PageCacheClassifier;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\RenderedPageResponse;
use Flex\Publication\Enums\CacheEnvelope;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Http\V1\ReadPage;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Queries\ReadPublishedPage;
use Flex\Publication\Queries\ResolvePage;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Redirects\RedirectRepository;
use Flex\Render\Data\AssetList;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use Flex\Render\Data\RenderedPage;
use Flex\Render\RenderMode;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tenant\Enums\IsolationMode;

final class RenderedPageResponseAndCachePolicyTest extends TestCase
{
    private const array THEME_ASSET = ['id' => 'agency', 'version' => '1', 'sha256' => 'hash', 'publicPath' => '/site.css'];

    public function test_cache_policy_registry_supports_default_rules_and_third_party_extensions(): void
    {
        $registry = CachePolicyRegistry::defaults();

        $staticView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'core.hero', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::ReleaseSnapshot, $registry->classify($staticView, '<section>Hero</section>'));

        $formsView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'forms.contact', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::Interactive, $registry->classify($formsView, '<form></form>'));

        $storeView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'store.catalog', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::LiveTagged, $registry->classify($storeView, '<div>Catalog</div>'));

        // Custom extension prefixes and classifiers plug in without modifying packages/publication.
        $registry->registerInteractivePrefix('crm.');
        $crmView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'crm.quote', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::Interactive, $registry->classify($crmView, '<div>Quote</div>'));

        $registry->addClassifier(new class implements PageCacheClassifier
        {
            public function classify(PageView $view, string $fragmentsHtml): ?CacheEnvelope
            {
                return str_contains($fragmentsHtml, 'data-custom-live') ? CacheEnvelope::LiveTagged : null;
            }
        });
        self::assertSame(CacheEnvelope::LiveTagged, $registry->classify($staticView, '<div data-custom-live>1</div>'));
    }

    public function test_extensions_cannot_make_private_or_live_content_public(): void
    {
        $registry = CachePolicyRegistry::defaults()->addClassifier(new class implements PageCacheClassifier
        {
            public function classify(PageView $view, string $fragmentsHtml): CacheEnvelope
            {
                return CacheEnvelope::ReleaseSnapshot;
            }
        });
        $private = new PageView(status: 200, code: 'ok', headers: [], generation: 1, privateResponse: true);
        $dynamic = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'custom', 'dynamic' => true]]);
        self::assertFalse(ReadPublishedPage::isPubliclyCacheable($private, ''));
        self::assertSame(CacheEnvelope::Interactive, $registry->classify($private, ''));
        self::assertSame(CacheEnvelope::Interactive, $registry->classify($dynamic, 'data-csrf'));
        self::assertSame(CacheEnvelope::LiveTagged, $registry->classify($dynamic, ''));
    }

    public function test_cache_headers_match_the_shared_cache_decision(): void
    {
        self::assertSame('public, max-age=60, stale-while-revalidate=300', CacheEnvelope::ReleaseSnapshot->cacheControlHeader());
        self::assertSame('private, no-store', CacheEnvelope::LiveTagged->cacheControlHeader());
        self::assertSame('private, no-store', CacheEnvelope::Interactive->cacheControlHeader());
    }

    public function test_rendered_page_projections_and_conditional_requests_keep_the_same_release(): void
    {
        $scope = $this->scope();
        $registry = $this->registry();
        $reader = $this->reader($registry);
        $view = new PageView(
            status: 200, code: 'ok', headers: ['Cache-Control' => 'private, no-store'],
            generation: 1, generationLabel: 'r1', manifestHash: 'h1', nodeId: 'n1', locale: 'ru',
            revision: 2, revisionLabel: 'v2', owner: 'cms.content', canonical: 'https://example.test/',
            seo: ['title' => 'Home'], release: 'b1', theme: 'agency', pinnedRegistry: $registry,
            cacheKey: 'key-1', cacheHit: true,
        );

        $dto = $reader->renderViewResponse($scope, $view);
        $etag = 'W/"1-b828a1554bcce467"';
        self::assertSame($etag, $dto->headers['ETag'] ?? null);
        self::assertSame(CacheEnvelope::ReleaseSnapshot, $dto->cacheEnvelope);
        self::assertStringContainsString('<title>Home</title>', $dto->html);
        self::assertSame([
            'headers' => $dto->headers,
            'html' => $dto->html,
            'cacheEnvelope' => 'release_snapshot',
        ], json_decode(json_encode($dto, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
        $expected = [
            'status' => 200,
            'code' => 'ok',
            'headers' => [
                'Cache-Control' => 'public, max-age=60, stale-while-revalidate=300',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'strict-origin-when-cross-origin',
                'X-Frame-Options' => 'SAMEORIGIN',
                'ETag' => $etag,
                'Vary' => 'Accept-Encoding',
            ],
            'etag' => $etag,
            'cacheable' => true,
            'cacheEnvelope' => 'release_snapshot',
            'generation' => 1,
            'generationLabel' => 'r1',
            'manifestHash' => 'h1',
            'nodeId' => 'n1',
            'locale' => 'ru',
            'revision' => 2,
            'revisionLabel' => 'v2',
            'canonical' => 'https://example.test/',
            'seo' => ['title' => 'Home'],
            'menu' => [],
            'globals' => [],
            'release' => 'b1',
            'theme' => 'agency',
            'assets' => ['styles' => [self::THEME_ASSET], 'scripts' => []],
            'pinnedManifestAssets' => [],
            'blocks' => [],
            'fragmentsHtml' => '',
            'html' => $dto->html,
            'cacheKey' => 'key-1',
            'cacheHit' => true,
        ];
        self::assertSame($expected, $dto->toArray());
        self::assertSame($expected, $reader->renderView($scope, $view));

        $ok = $dto->toHttpResponse('W/"other"');
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $ok->headers->get('Content-Type'));
        self::assertSame('b1', $ok->headers->get('X-Release'));
        self::assertSame($dto->html, $ok->getContent());

        $notModified = $dto->toHttpResponse(' '.$etag.' ');
        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame($etag, $notModified->headers->get('ETag'));
        self::assertSame('Accept-Encoding', $notModified->headers->get('Vary'));
        self::assertSame($ok->headers->get('Cache-Control'), $notModified->headers->get('Cache-Control'));
        self::assertSame('', $notModified->getContent());

        foreach ([
            new PageView(200, 'ok', ['ETag' => $etag], generation: 1, theme: 'agency', privateResponse: true),
            new PageView(200, 'ok', ['etag' => $etag], generation: 1, theme: 'agency', blocks: [['type' => 'store.catalog']]),
            new PageView(200, 'ok', ['Cache-Control' => 'private', 'cache-control' => 'public'], generation: 1, theme: 'agency', privateResponse: true),
        ] as $privateView) {
            $private = $reader->renderViewResponse($scope, $privateView);
            self::assertFalse($private->toArray()['cacheable']);
            self::assertNull($private->toArray()['etag']);
            self::assertSame('private, no-store', $private->headers['Cache-Control']);
            self::assertArrayNotHasKey('ETag', $private->headers);
            $response = $private->toHttpResponse($etag);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($private->html, $response->getContent());
            self::assertFalse($response->headers->has('ETag'));
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        }
    }

    public function test_private_page_overrides_a_public_envelope_at_the_http_boundary(): void
    {
        $page = new PageView(200, 'ok', [], generation: 1, nodeId: 'n1', release: 'b1', privateResponse: true);
        $content = new RenderedPage('site-1', 'b1', 'n1', RenderMode::Public, 'private', new AssetList([]), null, []);
        $dto = RenderedPageResponse::document($page, $content, $content->html, CacheEnvelope::ReleaseSnapshot);

        self::assertSame(CacheEnvelope::Interactive, $dto->cacheEnvelope);
        self::assertFalse($dto->toArray()['cacheable']);
        self::assertSame('private, no-store', $dto->headers['Cache-Control']);
        self::assertArrayNotHasKey('ETag', $dto->headers);
    }

    public function test_other_owners_and_errors_do_not_export_content_fields(): void
    {
        $scope = $this->scope();
        $reader = $this->reader($this->registry());
        $headers = ['Cache-Control' => 'private, no-store'];
        $route = new PageView(200, 'ok', $headers, generation: 7, generationLabel: 'r7', owner: 'catalog', target: 'x', release: 'b1');
        $result = $reader->renderViewResponse($scope, $route);
        self::assertSame([
            'status' => 200, 'code' => 'ok', 'headers' => $headers, 'releaseNo' => 7,
            'generation' => 7, 'generationLabel' => 'r7', 'owner' => 'catalog', 'target' => 'x',
            'canonical' => '', 'html' => '', 'blocks' => [],
        ], $result->toArray());
        self::assertNull($result->toHttpResponse()->headers->get('X-Release'));

        foreach ([null, 'r7'] as $label) {
            $error = new PageView(410, 'gone', $headers, generation: 7, generationLabel: $label, release: 'b1');
            $result = $reader->renderViewResponse($scope, $error);
            self::assertStringContainsString('Page Gone', $result->html);
            self::assertSame([
                'status' => 410, 'code' => 'gone', 'headers' => $headers + [
                    'X-Content-Type-Options' => 'nosniff',
                    'Referrer-Policy' => 'strict-origin-when-cross-origin',
                    'X-Frame-Options' => 'SAMEORIGIN',
                    'X-Robots-Tag' => 'noindex, nofollow',
                ],
                'releaseNo' => 7, 'generation' => 7, 'html' => $result->html,
            ] + ($label === null ? [] : ['generationLabel' => $label]), $result->toArray());
            self::assertNull($result->toHttpResponse()->headers->get('X-Release'));
        }
    }

    public function test_typed_render_preserves_fragments_and_layout_separately(): void
    {
        $page = new PageView(200, 'ok', ['Content-Type' => 'text/html'], generation: 1, nodeId: 'n1', release: 'b1');
        $fragments = new RenderedPage('site-1', 'b1', 'n1', RenderMode::Public, '<main>Hi</main>', new AssetList([]), null, []);
        $body = '<!doctype html><main>Hi</main>';
        $dto = RenderedPageResponse::document($page, $fragments, $body, CacheEnvelope::ReleaseSnapshot);

        self::assertSame($page, $dto->page());
        self::assertSame('<main>Hi</main>', $dto->toArray()['fragmentsHtml']);
        self::assertSame($body, $dto->toArray()['html']);
        self::assertSame($body, $dto->toHttpResponse()->getContent());

        self::assertFalse($dto->toHttpResponse($dto->headers['ETag'])->headers->has('Content-Type'));
        $changed = RenderedPageResponse::document($page, $fragments, $body.' ', CacheEnvelope::ReleaseSnapshot);
        self::assertNotSame($dto->headers['ETag'], $changed->headers['ETag']);
        self::assertSame(200, $changed->toHttpResponse($dto->headers['ETag'])->getStatusCode());
    }

    public function test_read_published_page_forwards_manual_redirect_from_injected_resolve_page(): void
    {
        $ctx = $this->scope();
        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: 1,
            baseReleaseNo: null,
            release: 'b1',
            theme: 'agency',
            documents: [],
            routes: [],
            canonicalDomain: 'example.test',
        );

        $redirectConn = new class extends Connection
        {
            public function __construct()
            {
                parent::__construct(static fn (): never => throw new RuntimeException('No PDO expected.'));
            }

            public function query(): QueryBuilder
            {
                return new class($this) extends QueryBuilder
                {
                    /** @param array<int|string, mixed>|string $columns */
                    public function first($columns = ['*']): ?stdClass
                    {
                        if ($this->from === 'pub_redirects') {
                            return (object) [
                                'id' => 'redir-1',
                                'locale' => 'en',
                                'source_path' => '/old-path',
                                'target_path' => '/new-path',
                                'status_code' => 301,
                                'is_active' => true,
                            ];
                        }

                        return null;
                    }
                };
            }
        };

        $releases = self::createStub(ReleaseRepository::class);
        $releases->method('head')->willReturn(new ReleaseRef($manifest->installationId, $manifest->siteId, $manifest->releaseNo));
        $releases->method('load')->willReturn($manifest);
        $releases->method('resolveRoute')->willReturn(null);

        $documents = new class implements DocumentRepository
        {
            public function latestPageRevisions(ExecutionContext $scope, bool $sealedOnly = false): array
            {
                return [];
            }

            public function handles(ExecutionContext $scope, array $uuids): array
            {
                return [];
            }

            public function sectionIds(ExecutionContext $scope): array
            {
                return [];
            }

            public function read(ExecutionContext $scope, RevisionKey $key): Revision
            {
                throw new RuntimeException('Not used.');
            }

            public function readDraft(ExecutionContext $scope, DocumentKey $key): ?DraftDocument
            {
                return null;
            }

            public function latestRevisionNumber(ExecutionContext $scope, DocumentKey $key): int
            {
                return 0;
            }

            public function readMany(ExecutionContext $scope, array $revisions): array
            {
                throw new RuntimeException('Not used.');
            }

            public function readReferences(ExecutionContext $scope, array $revisions): array
            {
                throw new RuntimeException('Not used.');
            }
        };

        $cache = new LaravelPageCache(new Repository(new ArrayStore));
        $registry = $this->registry();
        $redirects = new RedirectManager(new RedirectRepository($redirectConn));
        $authorizer = new PublicationAuthorizer(new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        });
        $resolvePage = new ResolvePage(
            releases: $releases,
            authorizer: $authorizer,
            documentRows: $documents,
            registry: $registry,
            cache: $cache,
            redirects: $redirects,
        );
        $reader = new ReadPublishedPage($resolvePage, $registry);

        $result = $reader->handle($ctx, null, '/old-path', 'example.test');

        self::assertSame(301, $result['status']);
        self::assertSame('manual_redirect', $result['code']);
        self::assertSame('https://example.test/new-path', $result['location']);
        self::assertIsArray($result['headers']);
        self::assertSame('https://example.test/new-path', $result['headers']['Location'] ?? null);
    }

    public function test_manual_redirects_302_307_308_and_non_ascii_encoding_and_security_guards(): void
    {
        $ctx = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: 1,
            baseReleaseNo: null,
            release: 'b1',
            theme: 'agency',
            documents: [],
            routes: [],
            canonicalDomain: 'example.test',
        );
        $documents = new class implements DocumentRepository
        {
            public function latestPageRevisions(ExecutionContext $scope, bool $sealedOnly = false): array
            {
                return [];
            }

            public function handles(ExecutionContext $scope, array $uuids): array
            {
                return [];
            }

            public function sectionIds(ExecutionContext $scope): array
            {
                return [];
            }

            public function read(ExecutionContext $scope, RevisionKey $key): Revision
            {
                throw new RuntimeException('Not used.');
            }

            public function readDraft(ExecutionContext $scope, DocumentKey $key): ?DraftDocument
            {
                return null;
            }

            public function latestRevisionNumber(ExecutionContext $scope, DocumentKey $key): int
            {
                return 0;
            }

            public function readMany(ExecutionContext $scope, array $revisions): array
            {
                throw new RuntimeException('Not used.');
            }

            public function readReferences(ExecutionContext $scope, array $revisions): array
            {
                throw new RuntimeException('Not used.');
            }
        };
        $releases = self::createStub(ReleaseRepository::class);
        $releases->method('head')->willReturn(new ReleaseRef($manifest->installationId, $manifest->siteId, $manifest->releaseNo));
        $releases->method('load')->willReturn($manifest);
        $releases->method('resolveRoute')->willReturn(null);
        $registry = $this->registry();

        foreach ([302, 307, 308] as $status) {
            $redirectConn = new class($status) extends Connection
            {
                public function __construct(private readonly int $statusCode)
                {
                    parent::__construct(static fn (): never => throw new RuntimeException('No PDO expected.'));
                }

                public function query(): QueryBuilder
                {
                    return new class($this, $this->statusCode) extends QueryBuilder
                    {
                        public function __construct(Connection $connection, private readonly int $statusCode)
                        {
                            parent::__construct($connection);
                        }

                        /** @param array<int|string, mixed>|string $columns */
                        public function first($columns = ['*']): ?stdClass
                        {
                            if ($this->from === 'pub_redirects') {
                                return (object) [
                                    'id' => 'redir-'.$this->statusCode,
                                    'locale' => 'ru',
                                    'source_path' => '/old',
                                    'target_path' => '/о-нас',
                                    'status_code' => $this->statusCode,
                                    'is_active' => true,
                                ];
                            }

                            return null;
                        }
                    };
                }
            };
            $cache = new LaravelPageCache(new Repository(new ArrayStore));
            $redirects = new RedirectManager(new RedirectRepository($redirectConn));
            $authorizer = new PublicationAuthorizer(new class implements AccessChecker
            {
                public function allowed(Principal $p, string $entityKey, string $action): bool
                {
                    return false;
                }

                public function canOnRecord(Principal $p, string $action, object $record): bool
                {
                    return false;
                }
            });
            $resolvePage = new ResolvePage(
                releases: $releases,
                authorizer: $authorizer,
                documentRows: $documents,
                registry: $registry,
                cache: $cache,
                redirects: $redirects,
            );
            $reader = new ReadPublishedPage($resolvePage, $registry);

            $expectedLocation = 'https://example.test/%D0%BE-%D0%BD%D0%B0%D1%81';
            $rendered = $reader->renderResponse($ctx, null, '/old', 'example.test');
            self::assertSame($status, $rendered->page()->status);
            self::assertSame('manual_redirect', $rendered->page()->code);
            self::assertSame($expectedLocation, $rendered->page()->location);
            self::assertSame([
                'status' => $status, 'code' => 'manual_redirect', 'location' => $expectedLocation,
                'headers' => ['Cache-Control' => 'private, no-store', 'Location' => $expectedLocation],
                'releaseNo' => 1, 'releaseLabel' => 'r1', 'generation' => 1, 'generationLabel' => 'r1',
                'owner' => null, 'target' => null, 'html' => '',
            ], $rendered->toArray());

            $httpResp = $rendered->toHttpResponse();
            self::assertSame($status, $httpResp->getStatusCode());
            self::assertSame($expectedLocation, $httpResp->headers->get('Location'));

            $opCtx = OperationContext::localFastRead(GuestPrincipal::instance(), $ctx->scope, 'ru', 'api');
            $v1Resp = (new ReadPage($resolvePage))->handle(
                ctx: $ctx,
                opCtx: $opCtx,
                pageRequest: new PageRequest('/old', 'example.test', 'page_v1'),
                policy: static fn (): AccessDecision => AccessDecision::Allow,
            );
            self::assertSame($status, $v1Resp->getStatusCode());
            self::assertSame($expectedLocation, $v1Resp->headers->get('Location'));
        }

        // RedirectManager::save() rejects normalized self-loop (/about -> /about/) and CRLF injection.
        $noopConn = new class extends Connection
        {
            public function __construct()
            {
                parent::__construct(static fn (): never => throw new RuntimeException('No PDO expected.'));
            }
        };
        $mgr = new RedirectManager(new RedirectRepository($noopConn));

        try {
            $mgr->save($ctx, '/about', '/about/', 301);
            self::fail('Expected redirect_cycle for /about -> /about/.');
        } catch (PublicationException $e) {
            self::assertSame('redirect_cycle', $e->errorCode);
        }

        try {
            $mgr->save($ctx, '/a', "https://example.test/b\r\nX-Injected: 1", 302);
            self::fail('Expected invalid_redirect_target for CRLF injection.');
        } catch (PublicationException $e) {
            self::assertSame('invalid_redirect_target', $e->errorCode);
        }
    }

    private function scope(): ExecutionContext
    {
        return new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: 'tenant-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('tenant-1', 'site', 'site-1'),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: 'app-cms',
        );
    }

    private function registry(): BlockRegistry
    {
        return new BlockRegistry(
            releaseId: 'b1',
            baseRelease: 'b1',
            profile: 'cms',
            blocks: [],
            themes: ['agency' => []],
            projects: [],
            assets: new ReleaseAssets(
                releaseId: 'b1',
                baseRelease: 'b1',
                profile: 'cms',
                themeply: [],
                themeAssets: ['agency' => self::THEME_ASSET],
                entries: [],
                manifestRelativePath: 'b1/manifest.json',
                publicAssetsDir: '/tmp',
                manifest: [],
            ),
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: '/tmp',
            checksum: '',
        );
    }

    private function reader(BlockRegistry $registry): ReadPublishedPage
    {
        $resolver = new ResolvePage(
            releases: self::createStub(ReleaseRepository::class),
            authorizer: new PublicationAuthorizer(self::createStub(AccessChecker::class)),
            documentRows: self::createStub(DocumentRepository::class),
            registry: $registry,
        );

        return new ReadPublishedPage($resolver, $registry);
    }
}
