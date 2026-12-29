<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Http;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\StrictJsonDecoder;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Http\V1\PageMapper;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Publication\Queries\ResolvePage;
use FlexCMS\Publication\Redirects\RedirectManager;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Publication\Seo\RobotsGenerator;
use FlexCMS\Publication\Seo\SitemapGenerator;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Contracts\SiteDirectory;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP boundary for CMS Publication admin commands and public GET/HEAD page delivery (T11-R1-06/07/13).
 *
 * STRICT SECURITY ORDER on protected publication endpoints (BEFORE payload decoding/validation):
 * 1. Domain/site resolution via ResolveSite::handle(SiteInput::http($request)) -> 404 hidden (site: null)
 * 2. Authentication check (auth()->user() instanceof SiteUser) -> 401 authentication_required (with resolved site!)
 * 3. Site membership & version verification (Viewer::authenticated($scope)) -> 403 forbidden (with resolved site!)
 * 4. CoreX AccessChecker `publish` right inside SiteExecution -> 403 forbidden (with resolved site!)
 * 5. ONLY THEN strict JSON decoding (duplicate key rejection) and ChangeSet/PublishInput validation -> 422 / 409 / 200
 *
 * Public GET/HEAD fallback route runs AFTER all system routes (`admin/*`, `api/*`, `pages/{slug}`, `media/*`),
 * resolves trusted canonical + alias hosts from `sit_domains`, serves full HTML5 document with SEO/canonical/menu,
 * and ALWAYS responds with `Cache-Control: private, no-store` (never stale 304).
 */
final readonly class PublicationRoutes
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private PreparePublication $prepare,
        private Publish $publish,
        private ReadPublishedPage $reader,
        private PublicationAuthorizer $authorizer = new PublicationAuthorizer,
        private StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder,
        private ?ResolvePage $resolvePage = null,
        private ?PageMapper $pageMapper = null,
    ) {}

    public static function registerLazy(Router $router): void
    {
        $router->post('admin/publication/prepare', static fn (Request $request): Response => app(self::class)->prepareEndpoint($request))->middleware('web');
        $router->post('admin/publication/publish', static fn (Request $request): Response => app(self::class)->publishEndpoint($request))->middleware('web');
        $router->match(['GET', 'HEAD'], 'public-page', static fn (Request $request): Response => app(self::class)->publicPageEndpoint($request));
        $router->get('sitemap.xml', static fn (Request $request): Response => app(self::class)->sitemapEndpoint($request));
        $router->get('robots.txt', static fn (Request $request): Response => app(self::class)->robotsEndpoint($request));
        $router->get('api/v1/page', static fn (Request $request): Response => app(self::class)->apiV1PageEndpoint($request));
        $router->get('api/v1/site', static fn (Request $request): Response => app(self::class)->apiV1SiteEndpoint($request));
        $router->get('api/v1/pages', static fn (Request $request): Response => app(self::class)->apiV1PagesEndpoint($request));
        $router->get('api/v1/menus/{key}', static fn (Request $request, string $key): Response => app(self::class)->apiV1MenuEndpoint($request, $key));
        $router->get('api/v1/redirects', static fn (Request $request): Response => app(self::class)->apiV1RedirectsEndpoint($request));

        // T11-R1-13: Real public GET/HEAD route registered as lowest-priority fallback AFTER all system routes!
        $router->fallback(static fn (Request $request): Response => app(self::class)->publicPathEndpoint($request));
    }

    public function sitemapEndpoint(Request $request): Response
    {
        try {
            $site = $this->resolvePublicSite($request);
            $xml = app(SitemapGenerator::class)->generate($site);

            return response($xml, 200, [
                'Content-Type' => 'application/xml; charset=UTF-8',
                'Cache-Control' => 'public, max-age=300',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Denied $e) {
            return response('', $e->getCode() !== 0 ? $e->getCode() : 404, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function robotsEndpoint(Request $request): Response
    {
        try {
            $site = $this->resolvePublicSite($request);
            $txt = app(RobotsGenerator::class)->generate($site);

            return response($txt, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'public, max-age=300',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Denied $e) {
            return response('', $e->getCode() !== 0 ? $e->getCode() : 404, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function apiV1SiteEndpoint(Request $request): Response
    {
        $requestId = (string) Str::uuid();
        try {
            $site = $this->resolvePublicSite($request);
            $manifest = app(GenerationRepository::class)->load($site, app(GenerationRepository::class)->head($site));

            return response()->json([
                'siteId' => $site->siteId,
                'locale' => $site->locale,
                'canonicalDomain' => $manifest?->canonicalDomain,
                'supportedLocales' => $manifest->supportedLocales ?? [$site->locale],
                'theme' => $manifest?->theme,
                'generation' => $manifest?->generation,
            ], 200, self::SECURITY_HEADERS);
        } catch (Denied $e) {
            return $this->apiProblem('api.v1.site', null, $e->getCode() !== 0 ? $e->getCode() : 404, 'not_found', 'Not Found', [], $requestId);
        }
    }

    public function apiV1PagesEndpoint(Request $request): Response
    {
        $requestId = (string) Str::uuid();
        try {
            $site = $this->resolvePublicSite($request);
            $repo = app(GenerationRepository::class);
            $manifest = $repo->load($site, $repo->head($site));
            $pages = [];
            if ($manifest !== null) {
                $domain = rtrim(strtolower($manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : 'localhost'), '/');
                foreach ($manifest->routes as $route) {
                    if ($route->kind !== 'canonical' || $route->owner !== 'cms.content') {
                        continue;
                    }
                    $path = CompileRoutes::encodeCanonicalPath($route->normalizedPath);
                    $pages[] = [
                        'nodeId' => $route->target,
                        'locale' => $route->locale,
                        'path' => $path,
                        'canonicalUrl' => 'https://'.$domain.$path,
                        'indexable' => $route->indexable,
                    ];
                }
            }

            return response()->json(['items' => $pages], 200, self::SECURITY_HEADERS);
        } catch (Denied $e) {
            return $this->apiProblem('api.v1.pages', null, $e->getCode() !== 0 ? $e->getCode() : 404, 'not_found', 'Not Found', [], $requestId);
        }
    }

    public function apiV1MenuEndpoint(Request $request, string $key): Response
    {
        $requestId = (string) Str::uuid();
        try {
            $site = $this->resolvePublicSite($request);
            $locale = is_string($request->query('locale')) && $request->query('locale') !== '' ? $request->query('locale') : $site->locale;
            $repo = app(GenerationRepository::class);
            $manifest = $repo->load($site, $repo->head($site));
            if ($manifest === null || ! isset($manifest->nodes[$key][$locale])) {
                return $this->apiProblem('api.v1.menu', $site->siteId, 404, 'not_found', 'Not Found', [], $requestId);
            }
            $docs = app(DocumentRepository::class);
            $rev = $docs->read($site, new RevisionKey(new DocumentKey($site, $key, $locale), $manifest->nodes[$key][$locale]));
            if (! $rev->body instanceof MenuBody) {
                return $this->apiProblem('api.v1.menu', $site->siteId, 404, 'not_found', 'Not Found', [], $requestId);
            }

            return response()->json([
                'menuId' => $key,
                'locale' => $locale,
                'items' => $rev->body->toArray()['items'],
            ], 200, self::SECURITY_HEADERS);
        } catch (Denied $e) {
            return $this->apiProblem('api.v1.menu', null, $e->getCode() !== 0 ? $e->getCode() : 404, 'not_found', 'Not Found', [], $requestId);
        }
    }

    public function apiV1RedirectsEndpoint(Request $request): Response
    {
        $requestId = (string) Str::uuid();
        try {
            $site = $this->resolvePublicSite($request);
            $items = app(RedirectManager::class)->all($site);

            return response()->json(['items' => $items], 200, self::SECURITY_HEADERS);
        } catch (Denied $e) {
            return $this->apiProblem('api.v1.redirects', null, $e->getCode() !== 0 ? $e->getCode() : 404, 'not_found', 'Not Found', [], $requestId);
        }
    }

    public function prepareEndpoint(Request $request): Response
    {
        return $this->guarded($request, 'publication.prepare', 'publish', function (SiteScope $scope, Viewer $viewer) use ($request): Response {
            $payload = $this->decodeStrictJson($request);
            $allowed = ['baseGeneration', 'revisions', 'theme', 'release', 'purpose', 'snapshots', 'domainAliases'];
            foreach (array_keys($payload) as $k) {
                if (! in_array($k, $allowed, true)) {
                    throw new PublicationException('unknown_field', 422, "Unknown field '{$k}' in prepare payload.");
                }
            }

            $baseGen = $this->parseOptionalGeneration($payload['baseGeneration'] ?? null);
            $revisions = $this->parseRevisions($payload['revisions'] ?? null, $scope->locale);
            $theme = is_string($payload['theme'] ?? null) ? $payload['theme'] : 'agency';
            $release = is_string($payload['release'] ?? null) ? $payload['release'] : 'b1';
            $purpose = is_string($payload['purpose'] ?? null) ? $payload['purpose'] : 'publish';

            // T11-R1-07: Forward validated snapshots from HTTP payload into ChangeSet!
            $snapshots = [];
            if (array_key_exists('snapshots', $payload)) {
                if (! is_array($payload['snapshots'])) {
                    throw new PublicationException('invalid_snapshots', 422, 'snapshots must be an object map.');
                }
                foreach ($payload['snapshots'] as $colName => $snap) {
                    if (! is_string($colName) || $colName === '' || ! is_array($snap)) {
                        throw new PublicationException('invalid_snapshots', 422, 'Each snapshot entry must map a collection name to an object.');
                    }
                    $snapshots[$colName] = $snap;
                }
            }

            $domainAliases = [];
            if (array_key_exists('domainAliases', $payload)) {
                if (! is_array($payload['domainAliases']) || ! array_is_list($payload['domainAliases'])) {
                    throw new PublicationException('invalid_domain_aliases', 422, 'domainAliases must be a list of hostnames.');
                }
                foreach ($payload['domainAliases'] as $h) {
                    if (! is_string($h) || trim($h) === '') {
                        throw new PublicationException('invalid_domain_aliases', 422, 'Each domain alias must be a non-empty string.');
                    }
                    $domainAliases[] = strtolower(trim($h));
                }
            }

            // T11-R1-06: Bind prepared candidate strictly to the server-side Laravel session ID!
            $sessionId = $this->requireServerSessionId($request);

            $candidate = $this->prepare->handle(
                scope: $scope,
                viewer: $viewer,
                changeSet: new ChangeSet(
                    baseGeneration: $baseGen,
                    revisions: $revisions,
                    snapshots: $snapshots,
                    theme: $theme,
                    release: $release,
                    purpose: $purpose,
                    domainAliases: $domainAliases,
                ),
                sessionId: $sessionId,
            );

            return response()->json($candidate->summary(), 200, self::SECURITY_HEADERS);
        });
    }

    public function publishEndpoint(Request $request): Response
    {
        return $this->guarded($request, 'publication.publish', 'publish', function (SiteScope $scope, Viewer $viewer) use ($request): Response {
            $payload = $this->decodeStrictJson($request);
            $allowed = ['operationKey', 'baseGeneration', 'revisions', 'impactRef', 'manifestRef', 'purpose'];
            foreach (array_keys($payload) as $k) {
                if (! in_array($k, $allowed, true)) {
                    throw new PublicationException('unknown_field', 422, "Unknown field '{$k}' in publish payload.");
                }
            }

            $headerOpKey = $request->headers->get('Idempotency-Key');
            $bodyOpKey = is_string($payload['operationKey'] ?? null) ? $payload['operationKey'] : '';
            $opKey = ($headerOpKey !== null && $headerOpKey !== '') ? $headerOpKey : $bodyOpKey;
            $baseGen = $this->parseOptionalGeneration($payload['baseGeneration'] ?? null);
            $revisions = $this->parseRevisions($payload['revisions'] ?? [], $scope->locale, allowEmpty: true);
            $impactRef = is_string($payload['impactRef'] ?? null) ? $payload['impactRef'] : '';
            $manifestRef = is_string($payload['manifestRef'] ?? null) ? $payload['manifestRef'] : '';
            $purpose = is_string($payload['purpose'] ?? null) ? $payload['purpose'] : 'publish';
            $sessionId = $this->requireServerSessionId($request);

            $receipt = $this->publish->handle(
                $scope,
                $viewer,
                new PublishInput(
                    operationKey: $opKey,
                    baseGeneration: $baseGen,
                    revisions: $revisions,
                    impactRef: $impactRef,
                    manifestRef: $manifestRef,
                    sessionId: $sessionId,
                    purpose: $purpose,
                ),
            );

            return response()->json($receipt->toArray(), 200, self::SECURITY_HEADERS);
        });
    }

    public function publicPageEndpoint(Request $request): Response
    {
        $queryPath = $request->query('path');
        $rawPath = is_string($queryPath) ? $queryPath : '/';

        return $this->servePublicPath($request, $rawPath);
    }

    public function apiV1PageEndpoint(Request $request): Response
    {
        $requestId = (string) Str::uuid();
        $resolvedSite = null;

        try {
            $resolvedSite = $this->resolvePublicSite($request);
            $viewer = Viewer::guest();

            return app(PublicExecution::class)->run($resolvedSite, $viewer, PublicAction::Read, function () use ($request, $resolvedSite, $viewer, $requestId): Response {
                $rawPath = $this->extractStrictApiPagePath($request);

                $resolver = $this->resolvePage ?? app(ResolvePage::class);
                $mapper = $this->pageMapper ?? app(PageMapper::class);
                $view = $resolver->handle(
                    $resolvedSite,
                    $viewer,
                    new PageRequest($rawPath, $request->getHost(), 'page_v1'),
                );

                if ($view->status === 200) {
                    if ($view->owner !== null && $view->owner !== 'cms.content') {
                        return $this->apiProblem('api.v1.page', $resolvedSite->siteId, 404, 'not_found', 'Not Found', [], $requestId);
                    }
                    if ($view->nodeId === null) {
                        return $this->apiProblem('api.v1.page', $resolvedSite->siteId, 404, 'not_found', 'Not Found', [], $requestId);
                    }
                    $payload = $mapper->map($view);
                    if ($request->isMethod('HEAD')) {
                        return response('', 200, self::SECURITY_HEADERS + ['Content-Type' => 'application/json']);
                    }

                    return response()->json($payload, 200, self::SECURITY_HEADERS);
                }

                if ($view->status === 301) {
                    return response('', 301, ($view->headers) + self::SECURITY_HEADERS);
                }

                if ($view->status === 410) {
                    return response('', 410, self::SECURITY_HEADERS);
                }

                return match ($view->status) {
                    400, 422 => $this->apiProblem(
                        'api.v1.page',
                        $resolvedSite->siteId,
                        422,
                        'invalid_input',
                        'Unprocessable Content',
                        [['field' => 'path', 'code' => 'invalid_input']],
                        $requestId,
                    ),
                    403 => $this->apiProblem('api.v1.page', $resolvedSite->siteId, 403, 'forbidden', 'Forbidden', [], $requestId),
                    503 => $this->apiProblem(
                        'api.v1.page',
                        $resolvedSite->siteId,
                        503,
                        'retry_later',
                        'Service Unavailable',
                        [],
                        $requestId,
                        ['Retry-After' => '5'],
                    ),
                    default => $this->apiProblem('api.v1.page', $resolvedSite->siteId, 404, 'not_found', 'Not Found', [], $requestId),
                };
            });
        } catch (Denied $e) {
            $status = $e->getCode() !== 0 ? $e->getCode() : 404;
            $code = match ($status) {
                403 => 'forbidden',
                422 => 'invalid_input',
                503 => 'retry_later',
                default => 'not_found',
            };
            $errors = $status === 422 && $e->getMessage() !== '' && $e->getMessage() !== 'invalid_input'
                ? [['field' => $e->getMessage(), 'code' => 'invalid_input']]
                : [];
            $extra = $status === 503 ? ['Retry-After' => '5'] : [];

            return $this->apiProblem('api.v1.page', $resolvedSite?->siteId, $status, $code, Response::$statusTexts[$status] ?? $code, $errors, $requestId, $extra);
        } catch (PublicationException $e) {
            $status = $e->httpStatus;
            $code = match ($status) {
                400, 422 => 'invalid_input',
                403 => 'forbidden',
                503 => 'retry_later',
                default => 'not_found',
            };
            $extra = $status === 503 ? ['Retry-After' => '5'] : [];

            return $this->apiProblem('api.v1.page', $resolvedSite?->siteId, $status, $code, Response::$statusTexts[$status] ?? $code, [], $requestId, $extra);
        }
    }

    private function extractStrictApiPagePath(Request $request): string
    {
        if ($request->getContent() !== '') {
            throw new Denied('body', 422);
        }

        $rawQuery = (string) $request->server->get('QUERY_STRING', '');
        if ($rawQuery === '') {
            throw new Denied('path', 422);
        }

        $pairs = explode('&', $rawQuery);
        if (count($pairs) !== 1) {
            $badField = 'query';
            foreach ($pairs as $pair) {
                $k = urldecode(explode('=', $pair, 2)[0]);
                if ($k !== 'path') {
                    $badField = $k !== '' ? $k : 'query';
                    break;
                }
                $badField = 'path';
            }
            throw new Denied($badField, 422);
        }

        $parts = explode('=', $pairs[0], 2);
        $key = urldecode($parts[0]);
        if ($key !== 'path' || ! isset($parts[1])) {
            throw new Denied($key !== '' ? $key : 'path', 422);
        }

        $rawPath = $request->query('path');
        if (! is_string($rawPath) || $rawPath === '') {
            throw new Denied('path', 422);
        }

        return $rawPath;
    }

    /**
     * @param  list<array{field: string, code: string}>  $errors
     * @param  array<string, string>  $extraHeaders
     */
    private function apiProblem(
        string $operation,
        ?string $siteId,
        int $status,
        string $code,
        string $title,
        array $errors,
        string $requestId,
        array $extraHeaders = [],
    ): Response {
        logger()->notice('publication.denied', [
            'operation' => $operation,
            'site' => $siteId,
            'reason' => $code,
            'requestId' => $requestId,
        ]);

        $body = [
            'type' => 'urn:flex:problem:'.str_replace('_', '-', $code),
            'title' => $title,
            'status' => $status,
            'code' => $code,
            'requestId' => $requestId,
        ];
        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        return response()->json(
            $body,
            $status,
            self::SECURITY_HEADERS + $extraHeaders + ['Content-Type' => 'application/problem+json'],
        );
    }

    public function publicPathEndpoint(Request $request): Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return response('', 405, ['Allow' => 'GET, HEAD', 'Cache-Control' => 'private, no-store']);
        }

        $serverUri = $request->server->get('REQUEST_URI');
        $rawUri = is_string($serverUri) && $serverUri !== '' ? $serverUri : $request->getRequestUri();
        if ($rawUri === '') {
            $rawUri = '/';
        }

        // System-owned prefixes use the single source of truth from CompileRoutes (T11-V2-R1-01).
        $parsedPath = parse_url($rawUri, PHP_URL_PATH);
        $pathPart = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
        $firstSegment = strtolower(rawurldecode(explode('/', ltrim($pathPart, '/'), 2)[0]));
        if ($firstSegment !== '' && in_array($firstSegment, CompileRoutes::collectReservedPrefixes(), true)) {
            return response('', 404, ['Cache-Control' => 'private, no-store']);
        }

        return $this->servePublicPath($request, $rawUri);
    }

    private function servePublicPath(Request $request, string $rawUri): Response
    {
        $resolvedSite = null;
        try {
            $resolvedSite = $this->resolvePublicSite($request);
            $viewer = Viewer::guest();
            $isHead = $request->isMethod('HEAD');

            return app(PublicExecution::class)->run($resolvedSite, $viewer, PublicAction::Read, function () use ($request, $resolvedSite, $viewer, $rawUri, $isHead): Response {
                return $this->reader->respond(
                    scope: $resolvedSite,
                    viewer: $viewer,
                    rawUri: $rawUri,
                    requestHost: $request->getHost(),
                    respond: static function (array $result) use ($request, $isHead): Response {
                        $status = (int) $result['status'];
                        $headers = ($result['headers'] ?? []) + ['Cache-Control' => 'private, no-store'];
                        if ($status === 200) {
                            $rawCacheControl = $headers['Cache-Control'] ?? null;
                            $cacheControl = is_string($rawCacheControl) ? $rawCacheControl : 'private, no-store';
                            $etag = isset($headers['ETag']) && is_string($headers['ETag']) ? $headers['ETag'] : null;
                            $isPublicCache = $etag !== null
                                && str_contains($cacheControl, 'public')
                                && ! str_contains($cacheControl, 'private')
                                && ! str_contains($cacheControl, 'no-store');

                            if ($isPublicCache && self::ifNoneMatchMatches((string) $request->headers->get('If-None-Match', ''), $etag)) {
                                return response('', 304, [
                                    'ETag' => $etag,
                                    'Cache-Control' => $cacheControl,
                                ] + (isset($headers['Vary']) ? ['Vary' => $headers['Vary']] : []));
                            }

                            $rawHtml = $result['html'] ?? null;

                            return response(
                                $isHead ? '' : (is_string($rawHtml) ? $rawHtml : ''),
                                200,
                                $headers + ['Content-Type' => 'text/html; charset=UTF-8'],
                            );
                        }

                        return response('', $status, $headers);
                    },
                );
            });
        } catch (Denied $e) {
            logger()->notice('publication.denied', [
                'operation' => 'publication.read_public',
                'site' => $resolvedSite?->siteId,
                'reason' => $e->getMessage(),
            ]);

            return response('', $e->getCode() !== 0 ? $e->getCode() : 404, ['Cache-Control' => 'private, no-store']);
        } catch (PublicationException $e) {
            logger()->notice('publication.denied', [
                'operation' => 'publication.read_public',
                'site' => $resolvedSite?->siteId,
                'reason' => $e->errorCode,
            ]);

            return response('', $e->httpStatus, ['Cache-Control' => 'private, no-store']);
        }
    }

    private static function ifNoneMatchMatches(string $header, string $etag): bool
    {
        if (trim($header) === '') {
            return false;
        }
        $normalize = static fn (string $tag): string => trim(preg_replace('/^W\//', '', trim($tag)) ?? '');
        $target = $normalize($etag);

        foreach (explode(',', $header) as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === '*' || ($target !== '' && hash_equals($target, $normalize($trimmed)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves canonical domain OR registered alias host in `sit_domains` through ResolveSite (T11-R1-13).
     */
    private function resolvePublicSite(Request $request): SiteScope
    {
        $resolver = app(ResolveSite::class);
        try {
            return $resolver->handle(SiteInput::http($request));
        } catch (Denied $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            $host = strtolower(trim($request->getHost()));
            if ($host === '') {
                throw $e;
            }
            $siteKey = app(SiteDirectory::class)->findActiveSiteKeyByHost($host);

            if ($siteKey === null) {
                throw $e;
            }

            return $resolver->handle(SiteInput::registered($siteKey));
        }
    }

    private function requireServerSessionId(Request $request): string
    {
        if (! $request->hasSession()) {
            throw new PublicationException('session_required', 403, 'Server session is required for publication commands.');
        }
        $id = $request->session()->getId();
        if ($id === '') {
            throw new PublicationException('session_required', 403, 'Invalid server session.');
        }

        return $id;
    }

    /**
     * @param  callable(SiteScope, Viewer): Response  $action
     */
    private function guarded(
        Request $request,
        string $operation,
        string $requiredRight,
        callable $action,
    ): Response {
        $requestId = (string) Str::uuid();
        $resolvedSite = null;

        try {
            // STEP 1: Domain & SiteScope resolution FIRST (before auth & before payload!)
            $resolvedSite = app(ResolveSite::class)->handle(SiteInput::http($request));

            // STEP 2: Authentication BEFORE payload!
            $user = app(Guard::class)->user();
            if (! $user instanceof SiteUser) {
                throw new PublicationException('authentication_required', 401, 'Authentication required.');
            }

            // STEP 3: Membership & SiteScope binding BEFORE payload!
            $viewer = Viewer::authenticated($resolvedSite);

            // STEP 4: CoreX SiteExecution + AccessChecker role check BEFORE payload!
            return app(SiteExecution::class)->run($resolvedSite, $viewer, function () use ($resolvedSite, $viewer, $requiredRight, $action): Response {
                $this->authorizer->assertAllowed($resolvedSite, $viewer, $requiredRight);

                return $action($resolvedSite, $viewer);
            });
        } catch (Denied $e) {
            $status = $e->getCode() !== 0 ? $e->getCode() : 403;
            $code = match ($status) {
                401 => 'authentication_required',
                404 => 'hidden',
                409 => 'conflict',
                410 => 'revoked',
                422 => 'invalid_input',
                default => 'forbidden',
            };

            return $this->problemResponse($operation, $resolvedSite?->siteId, $status, $code, $e->getMessage() !== '' ? $e->getMessage() : $code, [], $requestId);
        } catch (PublicationException $e) {
            return $this->problemResponse($operation, $resolvedSite?->siteId, $e->httpStatus, $e->errorCode, $e->getMessage(), $e->details, $requestId);
        }
    }

    /** @param array<string, mixed> $details */
    private function problemResponse(
        string $operation,
        ?string $siteId,
        int $status,
        string $code,
        string $title,
        array $details,
        string $requestId,
    ): Response {
        logger()->notice('publication.denied', [
            'operation' => $operation,
            'site' => $siteId,
            'reason' => $code,
            'requestId' => $requestId,
        ]);

        $body = [
            'type' => 'urn:flex:problem:'.str_replace('_', '-', $code),
            'status' => $status,
            'code' => $code,
            'title' => $title,
            'requestId' => $requestId,
        ];
        if ($details !== []) {
            $body['details'] = $details;
        }

        return response()->json(
            $body,
            $status,
            self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json'],
        );
    }

    /** @return array<string, mixed> */
    private function decodeStrictJson(Request $request): array
    {
        $raw = $request->getContent();
        if ($raw === '') {
            $all = $request->all();
            if ($all === []) {
                throw new PublicationException('invalid_input', 422, 'Request JSON body is required.');
            }

            $out = [];
            foreach ($all as $key => $value) {
                $out[(string) $key] = $value;
            }

            return $out;
        }

        try {
            return $this->jsonDecoder->decodeObject($raw);
        } catch (ContentException $e) {
            throw new PublicationException($e->errorCode, 422, $e->getMessage(), previous: $e);
        }
    }

    private function parseOptionalGeneration(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        if (is_int($raw)) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^g([1-9][0-9]*)$/', $raw, $m) === 1) {
            return (int) $m[1];
        }
        throw new PublicationException('invalid_base_generation', 422, 'baseGeneration must be null, positive int, or g<N>.');
    }

    /** @return array<string, array<string, int>> */
    private function parseRevisions(mixed $raw, string $defaultLocale, bool $allowEmpty = false): array
    {
        if (! is_array($raw)) {
            throw new PublicationException('invalid_revisions', 422, 'revisions must be an object map.');
        }
        if ($raw === [] && ! $allowEmpty) {
            throw new PublicationException('invalid_revisions', 422, 'revisions cannot be empty.');
        }

        $out = [];
        foreach ($raw as $nodeId => $val) {
            if (! is_string($nodeId) || $nodeId === '') {
                throw new PublicationException('invalid_revisions', 422, 'Invalid nodeId in revisions.');
            }
            if (is_int($val) && $val > 0) {
                $out[$nodeId][$defaultLocale] = $val;
            } elseif (is_string($val) && preg_match('/^[rwm]([1-9][0-9]*)$/', $val, $m) === 1) {
                $out[$nodeId][$defaultLocale] = (int) $m[1];
            } elseif (is_array($val)) {
                foreach ($val as $locale => $rev) {
                    if (! is_string($locale) || $locale === '') {
                        throw new PublicationException('invalid_revisions', 422, 'Invalid locale key in revisions.');
                    }
                    if (is_int($rev) && $rev > 0) {
                        $out[$nodeId][$locale] = $rev;
                    } elseif (is_string($rev) && preg_match('/^[rwm]([1-9][0-9]*)$/', $rev, $m) === 1) {
                        $out[$nodeId][$locale] = (int) $m[1];
                    } else {
                        throw new PublicationException('invalid_revisions', 422, "Invalid revision value for {$nodeId}/{$locale}.");
                    }
                }
            } else {
                throw new PublicationException('invalid_revisions', 422, "Invalid revision entry for {$nodeId}.");
            }
        }

        return $out;
    }
}
