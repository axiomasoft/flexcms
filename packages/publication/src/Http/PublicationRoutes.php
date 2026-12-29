<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Http;

use CoreX\Context\ExecutionContext;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Http\V1\ReadPage;
use FlexCMS\Publication\Redirects\RedirectManager;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Publication\Seo\RobotsGenerator;
use FlexCMS\Publication\Seo\SitemapGenerator;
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
        private ReadPage $readPage,
        private ReleaseRepository $releases,
        private SitemapGenerator $sitemap,
        private RobotsGenerator $robots,
        private RedirectManager $redirects,
    ) {}

    public static function registerLazy(Router $router): void
    {
        $router->get('sitemap.xml', static fn (Request $request): Response => app(self::class)->sitemapEndpoint($request));
        $router->get('robots.txt', static fn (Request $request): Response => app(self::class)->robotsEndpoint($request));
        $router->get('api/v1/page', static fn (Request $request): Response => app(self::class)->readPage->__invoke($request));
        $router->get('api/v1/site', static fn (Request $request): Response => app(self::class)->apiV1SiteEndpoint($request));
        $router->get('api/v1/pages', static fn (Request $request): Response => app(self::class)->apiV1PagesEndpoint($request));
        $router->get('api/v1/redirects', static fn (Request $request): Response => app(self::class)->apiV1RedirectsEndpoint($request));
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
            'locale' => $ctx->locale,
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
}
