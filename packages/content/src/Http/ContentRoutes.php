<?php

declare(strict_types=1);

namespace FlexCMS\Content\Http;

use FlexCMS\Content\CreatePage;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\StrictJsonDecoder;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\DraftVersion;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Content\Preview\PreviewSelection;
use FlexCMS\Content\Preview\PreviewSession;
use FlexCMS\Content\Preview\ResolveSelection;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP boundary for CMS Content editor & preview endpoints.
 *
 * STRICT SECURITY ORDER (enforced on every request BEFORE payload decoding/validation):
 * 1. Domain/site resolution via ResolveSite::handle(SiteInput::http($request)) -> 404 hidden (site: null)
 * 2. Authentication check (auth()->user() instanceof SiteUser) -> 401 authentication_required (with resolved site!)
 * 3. Site membership & version verification (Viewer::authenticated($scope)) -> 403 forbidden (with resolved site!)
 * 4. CoreX AccessChecker role/action authorization inside SiteExecution -> 403 forbidden (with resolved site!)
 * 5. ONLY THEN strict JSON decoding (duplicate key rejection) and payload validation -> 422 / 409 / 200
 *
 * Every denial logs `content.denied` with the resolved siteId (or null if domain resolution failed)
 * and returns `application/problem+json` with `Cache-Control: private, no-store` and `X-Robots-Tag: noindex, nofollow`.
 */
final readonly class ContentRoutes
{
    public function __construct(
        private SaveDraft $saveDraft,
        private IssuePreview $issuePreview,
        private ResolveSelection $resolveSelection,
        private ContentAuthorizer $authorizer = new ContentAuthorizer,
        private StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder,
    ) {}

    public function register(Router $router): void
    {
        $router->post('admin/content/pages', fn (Request $request): Response => $this->createPageEndpoint($request))->middleware('web');
        $router->post('admin/content/pages/{nodeId}/resume', fn (Request $request, string $nodeId): Response => $this->resumePageEndpoint($request, $nodeId))->middleware('web');
        $router->patch('admin/content/drafts/{nodeId}', fn (Request $request, string $nodeId): Response => $this->saveDraftEndpoint($request, $nodeId))->middleware('web');
        $router->post('admin/content/preview/select', fn (Request $request): Response => $this->resolveSelectionEndpoint($request))->middleware('web');
        $router->post('admin/content/preview/{nodeId}', fn (Request $request, string $nodeId): Response => $this->issuePreviewEndpoint($request, $nodeId))->middleware('web');
        $router->get('preview/{ticket}', fn (Request $request, string $ticket): Response => $this->renderPreviewEndpoint($request, $ticket))->middleware('web');
        $router->post('admin/content/publish/{nodeId}', fn (Request $request, string $nodeId): Response => $this->publishGateEndpoint($request, $nodeId))->middleware('web');
        $router->get('admin/content/editor/{nodeId}', fn (Request $request, string $nodeId): Response => $this->editorPageEndpoint($request, $nodeId))->middleware('web');
    }

    /**
     * Registers Content HTTP & Livewire editor routes lazily from ContentServiceProvider::boot()
     * so BlockRegistry and per-request services are resolved only when an endpoint is invoked.
     */
    public static function registerLazy(Router $router): void
    {
        $router->post('admin/content/pages', static fn (Request $request): Response => app(self::class)->createPageEndpoint($request))->middleware('web');
        $router->post('admin/content/pages/{nodeId}/resume', static fn (Request $request, string $nodeId): Response => app(self::class)->resumePageEndpoint($request, $nodeId))->middleware('web');
        $router->patch('admin/content/drafts/{nodeId}', static fn (Request $request, string $nodeId): Response => app(self::class)->saveDraftEndpoint($request, $nodeId))->middleware('web');
        $router->post('admin/content/preview/select', static fn (Request $request): Response => app(self::class)->resolveSelectionEndpoint($request))->middleware('web');
        $router->post('admin/content/preview/{nodeId}', static fn (Request $request, string $nodeId): Response => app(self::class)->issuePreviewEndpoint($request, $nodeId))->middleware('web');
        $router->get('preview/{ticket}', static fn (Request $request, string $ticket): Response => app(self::class)->renderPreviewEndpoint($request, $ticket))->middleware('web');
        $router->post('admin/content/publish/{nodeId}', static fn (Request $request, string $nodeId): Response => app(self::class)->publishGateEndpoint($request, $nodeId))->middleware('web');
        $router->get('admin/content/editor/{nodeId}', static fn (Request $request, string $nodeId): Response => app(self::class)->editorPageEndpoint($request, $nodeId))->middleware('web');
    }

    private function createPageEndpoint(Request $request): Response
    {
        return $this->guarded($request, 'page.create', 'write', null, function (SiteScope $scope, Viewer $viewer) use ($request): Response {
            $locale = $scope->locale;
            $nodeId = app(CreatePage::class)->handle($scope, $viewer, function () use ($request, &$locale): array {
                if ($request->isJson()) {
                    $payload = $this->decodeBody($request);
                } else {
                    $payload = array_diff_key($request->post(), ['_token' => true]);
                    if (isset($payload['index']) && in_array($payload['index'], ['0', '1'], true)) {
                        $payload['index'] = $payload['index'] === '1';
                    }
                }
                $header = $request->header('Idempotency-Key');
                if ($header !== null) {
                    $payload['operationKey'] = $header;
                }
                $rawLocale = $payload['locale'] ?? null;
                if (is_string($rawLocale) && $rawLocale !== '') {
                    $locale = $rawLocale;
                }

                /** @var array<string, mixed> $payload */
                return $payload;
            });
            $url = '/admin/content/editor/'.$nodeId.'?locale='.rawurlencode($locale);

            return $request->expectsJson()
                ? response()->json(['nodeId' => $nodeId, 'editorUrl' => $url], 201, IssuePreview::SECURITY_HEADERS)
                : redirect($url, 303)->withHeaders(IssuePreview::SECURITY_HEADERS);
        });
    }

    private function resumePageEndpoint(Request $request, string $nodeId): Response
    {
        return $this->guarded($request, 'page.resume', 'write', $nodeId, function (SiteScope $scope, Viewer $viewer) use ($request, $nodeId): Response {
            $rows = app(DocumentRows::class);
            if (! in_array($rows->findNode($scope, $nodeId)['kind'] ?? null, [NodeKind::Page, NodeKind::Menu], true)) {
                throw new ContentException('hidden', 404, 'Page not found in this site.');
            }
            $payload = $request->isJson() ? $this->decodeBody($request) : array_diff_key($request->post(), ['_token' => true]);
            foreach (array_keys($payload) as $field) {
                if (! in_array($field, ['operationKey', 'locale', 'revision', 'operations'], true)) {
                    throw new ContentException('unknown_field', 422, 'Unknown resume field.');
                }
            }
            $locale = $payload['locale'] ?? $scope->locale;
            $operationKey = $request->header('Idempotency-Key') ?? ($payload['operationKey'] ?? null);
            if (! is_string($locale) || ! is_string($operationKey)) {
                throw new ContentException('invalid_input', 422, 'Language and repeat key are required.');
            }
            $key = new DocumentKey($scope, $nodeId, $locale);
            $revision = $payload['revision'] ?? null;
            if (! $request->isJson() && is_string($revision) && preg_match('/^[1-9][0-9]{0,8}$/', $revision) === 1) {
                $revision = (int) $revision;
            }
            if (! is_int($revision) || $revision < 1) {
                throw new ContentException('invalid_revision', 422, 'Choose a saved revision.');
            }
            $initial = $rows->read($scope, new RevisionKey($key, $revision))->toDraftDocument();
            $operations = $payload['operations'] ?? [];
            if (! is_array($operations) || ($operations !== [] && $initial->kind !== NodeKind::Menu)) {
                throw new ContentException('invalid_input', 422, 'Only menu repair operations are supported on resume.');
            }
            /** @var list<array<string, mixed>> $normalizedOps */
            $normalizedOps = [];
            foreach ($operations as $operation) {
                if (! is_array($operation) || ($operation['op'] ?? null) !== 'set_menu_items') {
                    throw new ContentException('invalid_input', 422, 'Menu resume requires set_menu_items.');
                }
                /** @var array<string, mixed> $operation */
                $normalizedOps[] = $operation;
            }
            $receipt = $this->saveDraft->handle($scope, $viewer,
                new DraftPatch($nodeId, $locale, 0, app(BlockRegistry::class)->releaseId, $operationKey, $normalizedOps), $initial);
            $url = '/admin/content/editor/'.$nodeId.'?locale='.rawurlencode($locale);

            return $request->expectsJson()
                ? response()->json($receipt->toArray() + ['editorUrl' => $url], 200, IssuePreview::SECURITY_HEADERS)
                : redirect($url, 303)->withHeaders(IssuePreview::SECURITY_HEADERS);
        });
    }

    private function saveDraftEndpoint(Request $request, string $nodeId): Response
    {
        return $this->guarded($request, 'draft.save', 'write', $nodeId, function (SiteScope $scope, Viewer $viewer) use ($request, $nodeId): Response {
            $payload = $this->decodeBody($request);
            $headerKey = $request->headers->get('Idempotency-Key');
            $opKey = (is_string($headerKey) && $headerKey !== '')
                ? $headerKey
                : (is_string($payload['operationKey'] ?? null) ? $payload['operationKey'] : '');
            if ($opKey === '') {
                throw new ContentException('invalid_operation_key', 422, 'Idempotency-Key header or operationKey is required.');
            }
            unset($payload['operationKey']);
            $payload['nodeId'] = $payload['nodeId'] ?? $nodeId;
            if ($payload['nodeId'] !== $nodeId) {
                throw new ContentException('invalid_node_id', 422, 'Route nodeId does not match body nodeId.');
            }

            if (isset($payload['operations']) && is_array($payload['operations'])) {
                /** @var list<array<string, mixed>> $ops */
                $ops = [];
                foreach ($payload['operations'] as $op) {
                    if (! is_array($op)) {
                        throw new ContentException('invalid_input', 422, 'Each operation must be an object.');
                    }
                    /** @var array<string, mixed> $op */
                    $ops[] = $op;
                }
                $patch = new DraftPatch(
                    nodeId: $nodeId,
                    locale: is_string($payload['locale'] ?? null) ? $payload['locale'] : $scope->locale,
                    expectedVersion: $this->parseVersion($payload['expectedVersion'] ?? null),
                    schemaRef: is_string($payload['schemaRef'] ?? null) ? $payload['schemaRef'] : '',
                    operationKey: $opKey,
                    operations: $ops,
                    externalInput: true,
                );
            } else {
                $patch = DraftPatch::fromCommand($payload, $opKey, $scope->locale);
            }

            $receipt = $this->saveDraft->handle($scope, $viewer, $patch);

            return response()->json($receipt->toArray(), 200, IssuePreview::SECURITY_HEADERS);
        });
    }

    private function issuePreviewEndpoint(Request $request, string $nodeId): Response
    {
        return $this->guarded($request, 'preview.issue', 'preview', $nodeId, function (SiteScope $scope, Viewer $viewer) use ($request, $nodeId): Response {
            $payload = $this->decodeBody($request);
            $version = $this->parseVersion($payload['version'] ?? ($payload['draftVersion'] ?? null));
            $locale = is_string($payload['locale'] ?? null) ? $payload['locale'] : $scope->locale;
            $theme = is_string($payload['theme'] ?? null) ? $payload['theme'] : 'agency';
            $siteAlias = is_string($payload['siteAlias'] ?? null) ? $payload['siteAlias'] : null;
            $sessionId = PreviewSession::current();

            $ticket = $this->issuePreview->handle(
                scope: $scope,
                viewer: $viewer,
                draftVersion: new DraftVersion($nodeId, $locale, $version, $theme, $siteAlias),
                sessionId: $sessionId,
            );

            return response()->json([
                'token' => $ticket->token,
                'previewUrl' => $ticket->previewUrl,
                'draftVersion' => $ticket->draftVersion,
                'releaseId' => $ticket->releaseId,
                'expiresAt' => $ticket->expiresAt->format(DATE_ATOM),
                'markerCount' => count($ticket->opaqueMarkers),
            ], 200, IssuePreview::SECURITY_HEADERS);
        });
    }

    private function renderPreviewEndpoint(Request $request, string $ticket): Response
    {
        return $this->guarded($request, 'preview.render', 'preview', null, function (SiteScope $scope, Viewer $viewer) use ($ticket): Response {
            $sessionId = PreviewSession::current();
            $redeemed = $this->issuePreview->redeemHtml($scope, $viewer, $ticket, $sessionId);

            return response($redeemed['html'], 200, $redeemed['headers'] + ['Content-Type' => 'text/html; charset=UTF-8']);
        });
    }

    private function resolveSelectionEndpoint(Request $request): Response
    {
        return $this->guarded($request, 'preview.select', 'preview', null, function (SiteScope $scope, Viewer $viewer) use ($request): Response {
            $payload = $this->decodeBody($request);
            $sessionId = PreviewSession::current();
            $ticketToken = is_string($payload['ticket'] ?? null) ? $payload['ticket'] : '';
            $origin = is_string($payload['origin'] ?? null) ? $payload['origin'] : null;

            // Verify ticket validity (existence, site, session, principal, origin, expiry) BEFORE field validation!
            $this->resolveSelection->assertTicketValid($scope, $viewer, $ticketToken, $sessionId, $origin);

            $allowed = ['ticket', 'marker', 'origin', 'itemKey'];
            foreach (array_keys($payload) as $k) {
                if (! in_array($k, $allowed, true)) {
                    throw new ContentException('unknown_field', 422, "Unknown selection field '{$k}'.");
                }
            }

            $selection = new PreviewSelection(
                ticketToken: $ticketToken,
                marker: is_string($payload['marker'] ?? null) ? $payload['marker'] : '',
                sessionId: $sessionId,
                origin: $origin,
                itemKey: is_string($payload['itemKey'] ?? null) ? $payload['itemKey'] : null,
            );

            $target = $this->resolveSelection->handle($scope, $viewer, $selection);

            return response()->json($target->toArray(), 200, IssuePreview::SECURITY_HEADERS);
        });
    }

    private function editorPageEndpoint(Request $request, string $nodeId): Response
    {
        return $this->guarded($request, 'editor.open', 'preview', $nodeId, static function (SiteScope $scope) use ($request, $nodeId): Response {
            $locale = is_string($request->query('locale')) && $request->query('locale') !== ''
                ? $request->query('locale')
                : $scope->locale;
            $theme = is_string($request->query('theme')) && $request->query('theme') !== ''
                ? $request->query('theme')
                : 'agency';
            $siteAlias = is_string($request->query('siteAlias')) && $request->query('siteAlias') !== ''
                ? $request->query('siteAlias')
                : null;

            $editor = Livewire::mount('content.edit-page', [
                'nodeId' => $nodeId,
                'locale' => $locale,
                'theme' => $theme,
                'siteAlias' => $siteAlias,
            ]);

            /** @var view-string $viewName */
            $viewName = 'content::filament.editor-shell';
            $html = view($viewName, [
                'nodeId' => $nodeId,
                'locale' => $locale,
                'editor' => $editor,
            ])->render();

            return response($html, 200, IssuePreview::SECURITY_HEADERS + ['Content-Type' => 'text/html; charset=UTF-8']);
        });
    }

    /**
     * Explicit publish permission gate demonstrating that editor role is denied (403) before payload validation.
     */
    private function publishGateEndpoint(Request $request, string $nodeId): Response
    {
        return $this->guarded($request, 'content.publish', 'publish', $nodeId, static function (): Response {
            return response()->json(['status' => 'delegated_to_publication'], 202, IssuePreview::SECURITY_HEADERS);
        });
    }

    /**
     * @param  callable(SiteScope, Viewer): Response  $action
     */
    private function guarded(
        Request $request,
        string $operation,
        string $requiredRight,
        ?string $nodeId,
        callable $action,
    ): Response {
        $requestId = (string) Str::uuid();
        $resolvedSite = null;

        try {
            // STEP 1: Domain & SiteScope resolution FIRST (before auth & before payload!)
            $resolvedSite = app(ResolveSite::class)->handle(SiteInput::http($request));

            // STEP 2: Authentication BEFORE payload!
            $user = SiteUser::fromGuard();
            if (! $user instanceof SiteUser) {
                throw new ContentException('authentication_required', 401, 'Authentication required.');
            }

            // STEP 3: Membership & SiteScope binding BEFORE payload!
            $viewer = Viewer::authenticated($resolvedSite);

            // STEP 4: CoreX SiteExecution + AccessChecker role check BEFORE payload!
            return app(SiteExecution::class)->run($resolvedSite, $viewer, function () use ($resolvedSite, $viewer, $requiredRight, $nodeId, $action): Response {
                $this->authorizer->assertAllowed($resolvedSite, $viewer, $requiredRight, $nodeId);

                return $action($resolvedSite, $viewer);
            });
        } catch (Denied $e) {
            $rawStatus = $e->getCode();
            $status = $rawStatus !== 0 ? $rawStatus : 403;
            $code = match ($status) {
                401 => 'authentication_required',
                404 => 'hidden',
                409 => 'conflict',
                422 => 'invalid_input',
                default => 'forbidden',
            };
            $msg = $e->getMessage();

            return $this->problemResponse($operation, $resolvedSite?->siteId, $status, $code, $msg !== '' ? $msg : $code, [], $requestId);
        } catch (ContentException $e) {
            return $this->problemResponse($operation, $resolvedSite?->siteId, $e->httpStatus, $e->errorCode, $e->getMessage(), $e->errors, $requestId);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     */
    private function problemResponse(
        string $operation,
        ?string $siteId,
        int $status,
        string $code,
        string $title,
        array $errors,
        string $requestId,
    ): Response {
        logger()->notice('content.denied', [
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
        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        return response()->json(
            $body,
            $status,
            IssuePreview::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json'],
        );
    }

    /** @return array<string, mixed> */
    private function decodeBody(Request $request): array
    {
        $raw = $request->getContent();
        if ($raw === '') {
            /** @var array<string, mixed> $all */
            $all = $request->all();
            if ($all === []) {
                throw new ContentException('invalid_input', 422, 'Request JSON body is required.');
            }

            return $all;
        }

        return $this->jsonDecoder->decodeObject($raw);
    }

    private function parseVersion(mixed $raw): int
    {
        if (is_int($raw)) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^d([0-9]+)$/', $raw, $m) === 1) {
            return (int) $m[1];
        }
        throw new ContentException('invalid_expected_version', 422, 'Expected integer or d<N> version.');
    }
}
