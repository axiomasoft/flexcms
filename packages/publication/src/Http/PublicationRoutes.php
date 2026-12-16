<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Http;

use FlexCMS\Content\Documents\StrictJsonDecoder;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP boundary for CMS Publication admin commands and public page delivery.
 *
 * STRICT SECURITY ORDER on protected publication endpoints (BEFORE payload decoding/validation):
 * 1. Domain/site resolution via ResolveSite::handle(SiteInput::http($request)) -> 404 hidden (site: null)
 * 2. Authentication check (auth()->user() instanceof SiteUser) -> 401 authentication_required (with resolved site!)
 * 3. Site membership & version verification (Viewer::authenticated($scope)) -> 403 forbidden (with resolved site!)
 * 4. CoreX AccessChecker `publish` right inside SiteExecution -> 403 forbidden (with resolved site!)
 * 5. ONLY THEN strict JSON decoding (duplicate key rejection) and ChangeSet/PublishInput validation -> 422 / 409 / 200
 *
 * Every denial logs `publication.denied` with resolved `site` (or null when domain resolution failed)
 * and returns `application/problem+json` with `Cache-Control: private, no-store`.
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
        private PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
        private StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder(),
    ) {}

    public static function registerLazy(Router $router): void
    {
        $router->post('admin/publication/prepare', static fn (Request $request): Response => app(self::class)->prepareEndpoint($request))->middleware('web');
        $router->post('admin/publication/publish', static fn (Request $request): Response => app(self::class)->publishEndpoint($request))->middleware('web');
        $router->get('public-page', static fn (Request $request): Response => app(self::class)->publicPageEndpoint($request));
    }

    public function prepareEndpoint(Request $request): Response
    {
        return $this->guarded($request, 'publication.prepare', 'publish', function (SiteScope $scope, Viewer $viewer) use ($request): Response {
            $payload = $this->decodeStrictJson($request);
            $allowed = ['baseGeneration', 'revisions', 'theme', 'release', 'purpose', 'snapshots', 'domainAliases'];
            foreach (array_keys($payload) as $k) {
                if (!in_array($k, $allowed, true)) {
                    throw new PublicationException('unknown_field', 422, "Unknown field '{$k}' in prepare payload.");
                }
            }

            $baseGen = $this->parseOptionalGeneration($payload['baseGeneration'] ?? null);
            $revisions = $this->parseRevisions($payload['revisions'] ?? null, $scope->locale);
            $theme = is_string($payload['theme'] ?? null) ? $payload['theme'] : 'agency';
            $release = is_string($payload['release'] ?? null) ? $payload['release'] : 'b1';
            $purpose = is_string($payload['purpose'] ?? null) ? $payload['purpose'] : 'publish';
            $sessionId = (string) ($request->headers->get('X-Publication-Session') ?: 'http-session');

            $candidate = $this->prepare->handle(
                scope: $scope,
                viewer: $viewer,
                changeSet: new ChangeSet(
                    baseGeneration: $baseGen,
                    revisions: $revisions,
                    theme: $theme,
                    release: $release,
                    purpose: $purpose,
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
                if (!in_array($k, $allowed, true)) {
                    throw new PublicationException('unknown_field', 422, "Unknown field '{$k}' in publish payload.");
                }
            }

            $opKey = (string) ($request->headers->get('Idempotency-Key') ?: ($payload['operationKey'] ?? ''));
            $baseGen = $this->parseOptionalGeneration($payload['baseGeneration'] ?? null);
            $revisions = $this->parseRevisions($payload['revisions'] ?? [], $scope->locale, allowEmpty: true);
            $impactRef = is_string($payload['impactRef'] ?? null) ? $payload['impactRef'] : '';
            $manifestRef = is_string($payload['manifestRef'] ?? null) ? $payload['manifestRef'] : '';
            $purpose = is_string($payload['purpose'] ?? null) ? $payload['purpose'] : 'publish';
            $sessionId = (string) ($request->headers->get('X-Publication-Session') ?: 'http-session');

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
        $resolvedSite = null;
        try {
            $resolvedSite = app(ResolveSite::class)->handle(SiteInput::http($request));
            $viewer = Viewer::guest();

            return app(PublicExecution::class)->run($resolvedSite, $viewer, PublicAction::Read, function () use ($request, $resolvedSite, $viewer): Response {
                $rawPath = (string) ($request->query('path') ?? '/');
                $result = $this->reader->handle(
                    scope: $resolvedSite,
                    viewer: $viewer,
                    rawUri: $rawPath,
                    requestHost: (string) $request->getHost(),
                );

                $status = (int) $result['status'];
                $headers = $result['headers'] ?? ['Cache-Control' => 'private, no-store'];
                if ($status === 200) {
                    return response((string) ($result['html'] ?? ''), 200, $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
                }

                return response('', $status, $headers);
            });
        } catch (Denied $e) {
            logger()->notice('publication.denied', [
                'operation' => 'publication.read_public',
                'site' => $resolvedSite?->siteId,
                'reason' => $e->getMessage(),
            ]);

            return response('', $e->getCode() ?: 404, ['Cache-Control' => 'private, no-store']);
        }
    }

    /**
     * @param callable(SiteScope, Viewer): Response $action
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
            $user = auth()->user();
            if (!$user instanceof SiteUser) {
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
            $status = $e->getCode() ?: 403;
            $code = match ($status) {
                401 => 'authentication_required',
                404 => 'hidden',
                409 => 'conflict',
                410 => 'revoked',
                422 => 'invalid_input',
                default => 'forbidden',
            };

            return $this->problemResponse($operation, $resolvedSite?->siteId, $status, $code, $e->getMessage() ?: $code, [], $requestId);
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
        $raw = (string) $request->getContent();
        if ($raw === '') {
            $all = $request->all();
            if ($all === []) {
                throw new PublicationException('invalid_input', 422, 'Request JSON body is required.');
            }
            return $all;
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
        if (!is_array($raw)) {
            throw new PublicationException('invalid_revisions', 422, 'revisions must be an object map.');
        }
        if ($raw === [] && !$allowEmpty) {
            throw new PublicationException('invalid_revisions', 422, 'revisions cannot be empty.');
        }

        $out = [];
        foreach ($raw as $nodeId => $val) {
            if (!is_string($nodeId) || $nodeId === '') {
                throw new PublicationException('invalid_revisions', 422, 'Invalid nodeId in revisions.');
            }
            if (is_int($val) && $val > 0) {
                $out[$nodeId][$defaultLocale] = $val;
            } elseif (is_string($val) && preg_match('/^[rwm]([1-9][0-9]*)$/', $val, $m) === 1) {
                $out[$nodeId][$defaultLocale] = (int) $m[1];
            } elseif (is_array($val)) {
                foreach ($val as $locale => $rev) {
                    if (!is_string($locale) || $locale === '') {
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
