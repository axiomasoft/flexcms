<?php

declare(strict_types=1);

namespace Flex\Publication\Http;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Http\V1\ReadPage;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Publication\Search\PublishedPageSearchService;
use Flex\Publication\Seo\RobotsGenerator;
use Flex\Publication\Seo\SitemapGenerator;
use Flex\Site\Http\SiteRoutes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Clean-slate HTTP boundary for CMS Publication routes.
 * Delegates `/api/v1/page` to `Http\V1\ReadPage` (`core/operations`).
 */
final readonly class PublicationRoutes
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private ReleaseRepository $releases,
        private SitemapGenerator $sitemap,
        private RobotsGenerator $robots,
        private RedirectManager $redirects,
        private ?PublishedPageSearchService $search = null,
    ) {}

    public static function registerLazy(Router $router): void
    {
        $router->get('sitemap.xml', [self::class, 'sitemapEndpoint'])->middleware(SiteRoutes::DELIVERY)->name('publication.sitemap');
        $router->get('robots.txt', [self::class, 'robotsEndpoint'])->middleware(SiteRoutes::DELIVERY)->name('publication.robots');
        $router->get('api/v1/page', ReadPage::class)->middleware(SiteRoutes::DELIVERY)->name('publication.api.page');
        $router->get('api/v1/site', [self::class, 'apiV1SiteEndpoint'])->middleware(SiteRoutes::DELIVERY)->name('publication.api.site');
        $router->get('api/v1/pages', [self::class, 'apiV1PagesEndpoint'])->middleware(SiteRoutes::DELIVERY)->name('publication.api.pages');
        $router->get('api/v1/redirects', [self::class, 'apiV1RedirectsEndpoint'])->middleware(SiteRoutes::DELIVERY)->name('publication.api.redirects');
        $router->get('api/v1/search', [self::class, 'apiV1SearchEndpoint'])->middleware(SiteRoutes::DELIVERY)->name('publication.api.search');
        $router->post('mcp/v1', McpHttpController::class)->middleware(SiteRoutes::DELIVERY)->name('publication.mcp.v1');
        $router->get('admin/approvals/{batchId}', [ApprovalBatchController::class, 'show'])->middleware(SiteRoutes::STAFF)->name('publication.approvals.show');
        $router->post('admin/approvals/{batchId}/decide', [ApprovalBatchController::class, 'decide'])->middleware(SiteRoutes::STAFF)->name('publication.approvals.decide');
        $router->post('admin/approvals/{batchId}/execute', [ApprovalBatchController::class, 'execute'])->middleware(SiteRoutes::STAFF)->name('publication.approvals.execute');
        $router->fallback(PublicPageController::class)->middleware(SiteRoutes::DELIVERY)->name('publication.public.page');
    }

    public function sitemapEndpoint(Request $request): Response
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext) {
            return response('', 404, self::SECURITY_HEADERS);
        }

        return response($this->sitemap->generate($ctx), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function robotsEndpoint(Request $request): Response
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext) {
            return response('', 404, self::SECURITY_HEADERS);
        }

        return response($this->robots->generate($ctx), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function apiV1SiteEndpoint(Request $request): JsonResponse
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext) {
            return new JsonResponse(['code' => 'not_found'], 404, self::SECURITY_HEADERS);
        }

        $head = $this->releases->head($ctx);
        $manifest = $this->releases->load($ctx, $head);

        return new JsonResponse([
            'siteId' => $ctx->scope->scopeId,
            'locale' => $manifest instanceof Manifest && $manifest->locale !== '' ? $manifest->locale : $ctx->locale,
            'canonicalDomain' => $manifest?->canonicalDomain,
            'supportedLocales' => $manifest->supportedLocales ?? [$ctx->locale],
            'theme' => $manifest?->theme,
            'releaseNo' => $manifest?->releaseNo,
        ], 200, self::SECURITY_HEADERS);
    }

    public function apiV1PagesEndpoint(Request $request): JsonResponse
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext) {
            return new JsonResponse(['code' => 'not_found'], 404, self::SECURITY_HEADERS);
        }

        $head = $this->releases->head($ctx);
        $manifest = $this->releases->load($ctx, $head);
        $pages = [];
        if ($manifest instanceof Manifest && $head->releaseNo !== null) {
            $domain = rtrim(strtolower($manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : 'localhost'), '/');
            foreach ($this->releases->listRoutesForRelease($ctx, $head->releaseNo) as $route) {
                if (($route['kind'] ?? '') !== 'canonical') {
                    continue;
                }
                $path = CompileRoutes::encodeCanonicalPath((string) ($route['normalized_path'] ?? '/'));
                $pages[] = [
                    'documentId' => (string) ($route['target'] ?? ''),
                    'locale' => (string) ($route['locale'] ?? $ctx->locale),
                    'path' => $path,
                    'canonicalUrl' => 'https://'.$domain.$path,
                    'indexable' => (bool) ($route['indexable'] ?? false),
                ];
            }
        }

        return new JsonResponse(['items' => $pages], 200, self::SECURITY_HEADERS);
    }

    public function apiV1RedirectsEndpoint(Request $request): JsonResponse
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext) {
            return new JsonResponse(['code' => 'not_found'], 404, self::SECURITY_HEADERS);
        }

        return new JsonResponse(['items' => $this->redirects->all($ctx)], 200, self::SECURITY_HEADERS);
    }

    public function apiV1SearchEndpoint(Request $request): JsonResponse
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext || ! $this->search instanceof PublishedPageSearchService) {
            return new JsonResponse(['code' => 'not_found'], 404, self::SECURITY_HEADERS);
        }

        $q = $request->query('q');
        $query = is_string($q) ? trim($q) : '';
        $loc = $request->query('locale');
        $locale = is_string($loc) && trim($loc) !== '' ? trim($loc) : $ctx->locale;
        $rawLimit = $request->query('limit');
        $limit = is_numeric($rawLimit) ? max(1, min(100, (int) $rawLimit)) : 20;

        $hits = $query === '' ? [] : $this->search->search($ctx, $query, $locale, $limit);

        return new JsonResponse([
            'query' => $query,
            'locale' => $locale,
            'count' => count($hits),
            'items' => $hits,
        ], 200, self::SECURITY_HEADERS);
    }
}
