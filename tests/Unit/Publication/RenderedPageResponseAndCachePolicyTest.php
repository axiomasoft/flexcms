<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Data\AccessDecision;
use Flex\Access\GuestPrincipal;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Publication\Cache\CachePolicyRegistry;
use Flex\Publication\Contracts\PageCacheClassifier;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\RenderedPageResponse;
use Flex\Publication\Enums\CacheEnvelope;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Http\V1\ReadPage;
use Flex\Publication\Internal\InMemoryPageCache;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Queries\ReadPublishedPage;
use Flex\Publication\Queries\ResolvePage;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Redirects\RedirectRepository;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tenant\Enums\IsolationMode;

final class RenderedPageResponseAndCachePolicyTest extends TestCase
{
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

    public function test_rendered_page_response_round_trips_and_handles_etag_304(): void
    {
        $raw = [
            'status' => 200,
            'code' => 'ok',
            'headers' => ['ETag' => 'W/"1-abc"', 'Cache-Control' => 'public, max-age=60'],
            'etag' => 'W/"1-abc"',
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
            'assets' => ['styles' => [], 'scripts' => []],
            'pinnedManifestAssets' => [],
            'blocks' => [],
            'fragmentsHtml' => '<main>Hi</main>',
            'html' => '<!doctype html><main>Hi</main>',
            'cacheKey' => null,
            'cacheHit' => false,
        ];

        $dto = RenderedPageResponse::fromArray($raw);
        self::assertSame(CacheEnvelope::ReleaseSnapshot, $dto->cacheEnvelope);
        self::assertSame($raw, $dto->toArray());

        $okResp = $dto->toHttpResponse('W/"other"');
        self::assertSame(200, $okResp->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $okResp->headers->get('Content-Type'));
        self::assertSame('<!doctype html><main>Hi</main>', $okResp->getContent());

        $notModified = $dto->toHttpResponse('W/"1-abc"');
        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame('', $notModified->getContent());
    }

    public function test_read_published_page_forwards_manual_redirect_from_injected_resolve_page(): void
    {
        $ctx = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: 'tenant-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('tenant-1', 'site', 'site-1'),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: 'app-cms',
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

        $releases = new class($manifest) extends ReleaseRows
        {
            public function __construct(private readonly Manifest $manifest)
            {
                parent::__construct();
            }

            public function head(object $scope): ReleaseRef
            {
                return new ReleaseRef($this->manifest->installationId, $this->manifest->siteId, $this->manifest->releaseNo);
            }

            public function load(object $scope, ReleaseRef $ref): Manifest
            {
                return $this->manifest;
            }

            /** @return ?array{release_no: int, locale: string, kind: string, owner: string, target: string, canonical_path: ?string} */
            public function resolveRoute(object $scope, string $locale, string $normalizedPath, ?int $pinnedReleaseNo = null): ?array
            {
                return null;
            }
        };

        $documents = new class implements DocumentRepository
        {
            public function pageKeys(ExecutionContext $scope): array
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

            public function readReferences(ExecutionContext $scope, RevisionKey $key, NodeKind $kind = NodeKind::Page): ReferenceSet
            {
                throw new RuntimeException('Not used.');
            }
        };

        $cache = new InMemoryPageCache;
        $registry = new BlockRegistry(
            releaseId: 'b1',
            baseRelease: 'b1',
            profile: 'cms',
            blocks: [],
            themes: [],
            projects: [],
            assets: new ReleaseAssets(
                releaseId: 'b1',
                baseRelease: 'b1',
                profile: 'cms',
                themeply: [],
                themeAssets: [],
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
        $reader = new ReadPublishedPage(
            releases: $releases,
            documentRows: $documents,
            registry: $registry,
            cache: $cache,
            authorizer: $authorizer,
            resolvePage: $resolvePage,
        );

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
            public function pageKeys(ExecutionContext $scope): array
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

            public function readReferences(ExecutionContext $scope, RevisionKey $key, NodeKind $kind = NodeKind::Page): ReferenceSet
            {
                throw new RuntimeException('Not used.');
            }
        };
        $releases = new class($manifest) extends ReleaseRows
        {
            public function __construct(private readonly Manifest $manifest)
            {
                parent::__construct();
            }

            public function head(object $scope): ReleaseRef
            {
                return new ReleaseRef($this->manifest->installationId, $this->manifest->siteId, $this->manifest->releaseNo);
            }

            public function load(object $scope, ReleaseRef $ref): Manifest
            {
                return $this->manifest;
            }

            /** @return ?array{release_no: int, locale: string, kind: string, owner: string, target: string, canonical_path: ?string} */
            public function resolveRoute(object $scope, string $locale, string $normalizedPath, ?int $pinnedReleaseNo = null): ?array
            {
                return null;
            }
        };
        $registry = new BlockRegistry(
            releaseId: 'b1',
            baseRelease: 'b1',
            profile: 'cms',
            blocks: [],
            themes: [],
            projects: [],
            assets: new ReleaseAssets(
                releaseId: 'b1',
                baseRelease: 'b1',
                profile: 'cms',
                themeply: [],
                themeAssets: [],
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
            $cache = new InMemoryPageCache;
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
            $reader = new ReadPublishedPage(
                releases: $releases,
                documentRows: $documents,
                registry: $registry,
                cache: $cache,
                authorizer: $authorizer,
                resolvePage: $resolvePage,
            );

            $expectedLocation = 'https://example.test/%D0%BE-%D0%BD%D0%B0%D1%81';
            $rendered = $reader->renderResponse($ctx, null, '/old', 'example.test');
            self::assertSame($status, $rendered->status);
            self::assertSame('manual_redirect', $rendered->code);
            self::assertSame($expectedLocation, $rendered->location);
            self::assertSame($status, $rendered->toArray()['status']);
            self::assertSame($expectedLocation, $rendered->toArray()['location']);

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
}
