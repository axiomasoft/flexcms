<?php

declare(strict_types=1);

namespace Flex\Publication\Queries;

use Closure;
use Flex\Access\Data\AccessDecision;
use Flex\Access\GuestPrincipal;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Editing\ResolveField;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Publication\BlockSnapshotRegistry;
use Flex\Publication\Cache\CachePolicyRegistry;
use Flex\Publication\Contracts\BlockSnapshotProvider;
use Flex\Publication\Contracts\ExtensionGate;
use Flex\Publication\Contracts\FieldPolicy;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageOperationResult;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Enums\CacheEnvelope;
use Flex\Publication\Exceptions\PageCacheWriteFailed;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Render\Data\BlockRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use PDOException;

/**
 * @phpstan-type PageLayout array{sections: array<string, array{values: array<string, mixed>, ancestors: list<string>}>, menu: list<array{menuId: string, label: string, href: string, targetNodeId: ?string, openInNewTab?: bool, children?: list<array{label: string, href: string, targetNodeId: ?string, openInNewTab?: bool}>}>, globals: array<string, array<string, mixed>>, grants: array<string, array<string, array<string, mixed>>>}
 *
 * Single-head public page query — sole source of truth for PHP, Blade, and HTTP API v1
 * (0 internal HTTP calls). Always reads `pub_release_heads` directly on origin.
 */
final readonly class ResolvePage
{
    private PageBlockHydrator $hydrator;

    private MediaGrantVisibilityFilter $mediaFilter;

    private PageResponseAssembler $assembler;

    public function __construct(
        private ReleaseRepository $releases,
        private PublicationAuthorizer $authorizer,
        private DocumentRepository $documentRows,
        private BlockRegistry $registry,
        private ?PageCache $cache = null,
        ResolveField $resolveField = new ResolveField,
        ?ExtensionGate $extensionGate = null,
        private ?ReleaseStore $releaseStore = null,
        private ?CollectPageReferences $collectReferences = null,
        private ?FieldPolicy $fieldPolicy = null,
        private ?BlockSnapshotRegistry $snapshotRegistry = null,
        private ?RedirectManager $redirects = null,
        ?EffectiveValuesResolver $effectiveValues = null,
        ?PlacementVisibilityService $mediaVisibility = null,
        private CachePolicyRegistry $cachePolicy = new CachePolicyRegistry,
    ) {
        $this->mediaFilter = new MediaGrantVisibilityFilter($mediaVisibility);
        $effective = $effectiveValues ?? new EffectiveValuesResolver($this->snapshotRegistry);
        $this->hydrator = new PageBlockHydrator(
            resolveField: $resolveField,
            extensionGate: $extensionGate,
            fieldPolicy: $this->fieldPolicy,
            effectiveValues: $effective,
        );
        $this->assembler = new PageResponseAssembler($this->mediaFilter);
    }

    /**
     * Executes page resolution through `core/operations` (`LocalOperationExecutor`)
     * enforcing default-deny authorization even in `ExecutionMode::LocalFastRead`.
     *
     * @param  ?(Closure(OperationContext, string, string): AccessDecision)  $policy
     */
    public function executeOperation(
        ExecutionContext $ctx,
        OperationContext $opCtx,
        PageRequest $request,
        ?LocalOperationExecutor $executor = null,
        ?Closure $policy = null,
    ): PageOperationResult {
        $exec = $executor ?? new LocalOperationExecutor($this->authorizer->accessChecker());

        $resolvedView = null;
        $result = $exec->executeRead(
            context: $opCtx,
            entityKey: 'pub.page',
            action: 'read',
            input: ['rawUri' => $request->rawUri, 'host' => $request->requestHost, 'representation' => $request->representation],
            handler: function () use ($ctx, $opCtx, $request, &$resolvedView): array {
                $resolvedView = $this->handle($ctx, $opCtx->principal, $request);

                return $resolvedView->toProjection();
            },
            allowedFields: null,
            policy: $policy,
        );

        return new PageOperationResult(
            read: $result,
            view: $resolvedView,
        );
    }

    public function handle(ExecutionContext $scope, ?Principal $viewer, PageRequest $request): PageView
    {
        $ctx = $scope;
        $this->authorizer->assertPublicReadContext($ctx, $viewer);

        $baseHeaders = ['Cache-Control' => 'private, no-store'];

        try {
            $norm = CompileRoutes::normalizeRequestPath($request->rawUri);
        } catch (PublicationException $e) {
            return new PageView(status: $e->httpStatus, code: $e->errorCode, headers: $baseHeaders);
        }

        $normalizedPath = $norm['normalized'];

        // Origin always reads `pub_release_heads` directly so lost outbox messages never yield stale heads.
        try {
            $head = $this->releases->head($ctx);
        } catch (QueryException|PDOException) {
            return new PageView(status: 503, code: 'head_unverified', headers: $baseHeaders);
        }

        if ($head->releaseNo === null) {
            return new PageView(status: 404, code: 'not_published', headers: $baseHeaders);
        }

        $pinnedRel = $head->releaseNo;
        if (! $norm['redirectNeeded'] && $head->manifestHash !== null && $this->canShare($viewer)) {
            $key = PageRequest::buildKey($ctx, $pinnedRel, $normalizedPath, $ctx->locale, $request->representation, $head->manifestHash);
            $hit = $this->cached($key, $request->requestHost, $head->manifestHash, $pinnedRel);
            if ($hit instanceof PageView) {
                return $hit;
            }
        }

        try {
            $manifest = $this->releases->load($ctx, $head);
            if (! $manifest instanceof Manifest) {
                return new PageView(
                    status: 404,
                    code: 'not_found',
                    headers: $baseHeaders,
                    generation: $pinnedRel,
                    generationLabel: 'r'.$pinnedRel,
                );
            }
            $defaultLocale = $manifest->locale !== '' ? $manifest->locale : $ctx->locale;
            $supportedLocales = $manifest->supportedLocales !== [] ? $manifest->supportedLocales : [$defaultLocale];
            $locale = CompileRoutes::detectLocale($normalizedPath, $defaultLocale, $supportedLocales);
            $route = $this->releases->resolveRoute($ctx, $locale, $normalizedPath, $pinnedRel);
            if ($manifest->canonicalDomain === '') {
                return new PageView(
                    status: 500,
                    code: 'manifest_incomplete',
                    headers: $baseHeaders,
                    generation: $pinnedRel,
                    generationLabel: 'r'.$pinnedRel,
                );
            }
            $canonicalDomain = $manifest->canonicalDomain;
            if ($manifest->domainAliases === []) {
                $domainAliases = [];
            } else {
                $canonicalLowerTmp = strtolower($canonicalDomain);
                $domainAliases = array_values(array_unique(array_filter(
                    array_map(strtolower(...), $manifest->domainAliases),
                    static fn (string $h): bool => $h !== '' && $h !== $canonicalLowerTmp,
                )));
            }
        } catch (QueryException|PDOException) {
            return new PageView(status: 503, code: 'head_unverified', headers: $baseHeaders);
        }

        if ($route === null) {
            try {
                if ($this->redirects instanceof RedirectManager) {
                    $manual = $this->redirects->match($ctx, $normalizedPath, $locale);
                    if ($manual !== null) {
                        if ($manual['statusCode'] === 410) {
                            return new PageView(
                                status: 410,
                                code: 'gone',
                                headers: $baseHeaders,
                                generation: $pinnedRel,
                                generationLabel: 'r'.$pinnedRel,
                            );
                        }
                        if ($manual['targetPath'] !== '') {
                            $target = str_starts_with($manual['targetPath'], '/')
                                ? 'https://'.strtolower($canonicalDomain).CompileRoutes::encodeCanonicalPath($manual['targetPath'])
                                : $manual['targetPath'];

                            return new PageView(
                                status: $manual['statusCode'],
                                code: 'manual_redirect',
                                headers: $baseHeaders + ['Location' => $target],
                                generation: $pinnedRel,
                                generationLabel: 'r'.$pinnedRel,
                                location: $target,
                            );
                        }
                    }
                }
            } catch (QueryException|PDOException) {
                // Fall through to 404 if pub_redirects table is unavailable.
            }

            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
            );
        }

        if ($route['kind'] === 'gone') {
            return new PageView(
                status: 410,
                code: 'gone',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
            );
        }

        $hostLower = strtolower($request->requestHost);
        $canonicalLower = strtolower($canonicalDomain);
        $isAliasHost = $hostLower !== '' && $hostLower !== $canonicalLower && in_array($hostLower, $domainAliases, true);

        if ($route['kind'] === 'redirect') {
            $targetPath = $route['canonical_path'] ?? '/';
            $location = 'https://'.$canonicalLower.CompileRoutes::encodeCanonicalPath($targetPath);

            return new PageView(
                status: 301,
                code: 'redirect',
                headers: $baseHeaders + ['Location' => $location],
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
                owner: $route['owner'],
                target: $route['target'],
                location: $location,
            );
        }

        if ($norm['redirectNeeded'] || $isAliasHost) {
            $location = 'https://'.$canonicalLower.CompileRoutes::encodeCanonicalPath($normalizedPath);

            return new PageView(
                status: 301,
                code: 'canonical_redirect',
                headers: $baseHeaders + ['Location' => $location],
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
                owner: $route['owner'],
                target: $route['target'],
                location: $location,
            );
        }

        $canonicalPath = CompileRoutes::encodeCanonicalPath($normalizedPath);
        $canonicalUrl = 'https://'.$canonicalLower.$canonicalPath;

        if ($route['owner'] !== 'cms.content' && $route['owner'] !== 'cms.page') {
            return new PageView(
                status: 200,
                code: 'ok',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
                owner: $route['owner'],
                target: $route['target'],
                canonical: $canonicalUrl,
                canonicalPath: $canonicalPath,
            );
        }

        return $this->page($scope, $viewer, $manifest, $route['target'], $locale, $normalizedPath, $request->representation);
    }

    private function canShare(?Principal $viewer): bool
    {
        // Live visibility must be re-evaluated even if the previous decision closed no fields.
        return $this->cache instanceof PageCache && ! $this->fieldPolicy instanceof FieldPolicy && (! $viewer instanceof Principal || $viewer instanceof GuestPrincipal);
    }

    private function cached(string $key, string $host, string $hash, int $releaseNo): ?PageView
    {
        $entry = $this->cache?->get($key);
        $data = $entry['pageView'] ?? null;
        if (! is_array($data) || ($data['manifestHash'] ?? null) !== $hash || ($data['generation'] ?? null) !== $releaseNo
            || ($data['cacheKey'] ?? null) !== $key || ! is_string($data['release'] ?? null)) {
            return null;
        }

        $registry = $this->resolveRelease($data['release']);
        if (! $registry instanceof BlockRegistry || $registry->checksum !== ($entry['checksum'] ?? null)) {
            return null;
        }
        $view = PageView::fromCache($data, $registry);
        if (! $view instanceof PageView || ($host !== '' && parse_url($view->canonical, PHP_URL_HOST) !== strtolower($host))
            || ! $this->cacheableSnapshot($view)) {
            return null;
        }

        return $view;
    }

    private function cacheableSnapshot(PageView $view): bool
    {
        if ($this->cachePolicy->classify($view, '') !== CacheEnvelope::ReleaseSnapshot) {
            return false;
        }

        // CLI and HTTP may register different providers under the same compiled block checksum.
        // Provider results have no independent, immutable version pin in the projection.
        if ($this->snapshotRegistry instanceof BlockSnapshotRegistry && $this->snapshotRegistry->all() !== []) {
            foreach ($view->blocks as $block) {
                if ($this->snapshotRegistry->forBlock((string) ($block['type'] ?? '')) instanceof BlockSnapshotProvider) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @internal Called only with the verified immutable release from the publication consumer.
     * @return list<string>
     */
    public function warm(ExecutionContext $scope, Manifest $manifest): array
    {
        $this->authorizer->assertPublicReadContext($scope, null);
        if (! $this->canShare(null) || $manifest->activeExtensions !== [] || $manifest->canonicalDomain === ''
            || $manifest->installationId !== $scope->installationId || $manifest->siteId !== $scope->scope->scopeId) {
            return [];
        }

        // The event can originate from CLI or MCP. A web reader starts at the site locale.
        $scope = ExecutionContext::fromScalarProjection(['channel' => 'web', 'locale' => $manifest->locale] + $scope->toScalarProjection());
        $keys = [];
        $layouts = [];
        foreach ($manifest->routes as $route) {
            if ($route->kind !== 'canonical' || ! in_array($route->owner, ['cms.content', 'cms.page'], true)) {
                continue;
            }

            $locale = CompileRoutes::detectLocale($route->normalizedPath, $scope->locale, $manifest->supportedLocales);
            if ($locale !== $route->locale) {
                continue;
            }

            $layouts[$locale] ??= $this->layout($scope, $manifest, $locale);
            if (isset($layouts[$locale]['grants'][$route->target])) {
                continue;
            }
            $view = $this->page($scope, null, $manifest, $route->target, $locale, $route->normalizedPath, 'html', $layouts[$locale]);
            if ($view?->cacheKey !== null) {
                $keys[] = $view->cacheKey;
            }
        }

        return $keys;
    }

    /**
     * @param  ?PageLayout  $warmLayout  Shared across the locale during a background pass only.
     * @return ($warmLayout is null ? PageView : PageView|null)
     */
    private function page(
        ExecutionContext $scope,
        ?Principal $viewer,
        Manifest $manifest,
        string $docId,
        string $locale,
        string $normalizedPath,
        string $representation,
        ?array $warmLayout = null,
    ): ?PageView {
        $pinnedRel = $manifest->releaseNo;
        $canonicalPath = CompileRoutes::encodeCanonicalPath($normalizedPath);
        $canonicalUrl = 'https://'.strtolower($manifest->canonicalDomain).$canonicalPath;
        $baseHeaders = ['Cache-Control' => 'private, no-store'];
        $pageRevNum = $manifest->documents[$docId][$locale] ?? null;
        if ($pageRevNum === null) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
            );
        }

        $pinnedRegistry = $this->resolveRelease($manifest->release);
        if (! $pinnedRegistry instanceof BlockRegistry) {
            return new PageView(
                status: 503,
                code: 'release_unavailable',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
            );
        }

        $expectedChecksum = $manifest->assets['registryChecksum'] ?? null;
        if (is_string($expectedChecksum) && $expectedChecksum !== '' && ! hash_equals($expectedChecksum, $pinnedRegistry->checksum)) {
            return new PageView(
                status: 503,
                code: 'release_checksum_mismatch',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
            );
        }

        $pageRev = $this->documentRows->read($scope, new RevisionKey(new DocumentKey($scope, $docId, $locale), $pageRevNum));
        if (! $pageRev->body instanceof PageBody) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
            );
        }

        $viewer ??= GuestPrincipal::instance();
        $layout = $warmLayout ?? $this->layout($scope, $manifest, $locale);
        $grantsByPlacement = $layout['grants'][$docId] ?? [];
        $themeDefaults = $manifest->themeDefaults !== []
            ? $manifest->themeDefaults
            : EffectiveValuesResolver::resolveThemeDefaults($pinnedRegistry, $manifest->theme);

        $snapshotRegistry = $this->snapshotRegistry;

        $planned = $this->hydrator->plan(
            scope: $scope,
            viewer: $viewer,
            manifest: $manifest,
            body: $pageRev->body,
            pinnedRegistry: $pinnedRegistry,
            resolvedSections: $layout['sections'],
            lockedByInstance: $manifest->lockedValues,
            themeDefaults: $themeDefaults,
            snapshotRegistry: $snapshotRegistry,
        );

        // Even a required live block may be offline. It cannot be warmed and must not
        // abort delivery for the other routes of an already committed release.
        if ($warmLayout !== null && $planned['hasLiveBlocks']) {
            return null;
        }

        $collected = ['placements' => [], 'entities' => []];
        if ($planned['referenceInputs'] !== []) {
            $collector = $this->collectReferences ?? new CollectPageReferences($snapshotRegistry);
            $collected = $collector->collect($scope, $viewer, $manifest, $planned['referenceInputs']);
        }

        $assembled = $this->assembler->assembleBlocks(
            scope: $scope,
            viewer: $viewer,
            locale: $locale,
            nodeId: $docId,
            canonicalPath: $canonicalPath,
            orderedEntries: $planned['orderedEntries'],
            collected: $collected,
            grantsByPlacement: $grantsByPlacement,
        );

        $private = ! $viewer instanceof GuestPrincipal || $this->fieldPolicy instanceof FieldPolicy
            || $manifest->activeExtensions !== [] || $grantsByPlacement !== [];
        $pageView = new PageView(
            status: 200,
            code: 'ok',
            headers: $baseHeaders,
            generation: $pinnedRel,
            generationLabel: 'r'.$pinnedRel,
            manifestHash: $manifest->manifestHash,
            nodeId: $docId,
            locale: $locale,
            revision: $pageRevNum,
            revisionLabel: $pageRev->key->label($pageRev->kind),
            canonical: $canonicalUrl,
            canonicalPath: $canonicalPath,
            seo: $pageRev->body->seo,
            menu: $layout['menu'],
            release: $manifest->release,
            theme: $manifest->theme,
            blocks: $assembled['blocks'],
            entities: $assembled['entities'],
            presentations: $assembled['presentations'],
            pinnedRegistry: $pinnedRegistry,
            cacheHit: false,
            closedFields: $planned['closedFields'],
            pinnedManifestAssets: $manifest->assets,
            globals: $layout['globals'],
            privateResponse: $private,
        );

        if ($this->cache instanceof PageCache && $this->cacheableSnapshot($pageView)) {
            $cacheKey = PageRequest::buildKey($scope, $pinnedRel, $normalizedPath, $scope->locale, $representation, $manifest->manifestHash);
            $projection = $pageView->withCacheKey($cacheKey);
            $payload = $projection->cachePayload();
            try {
                if ($payload !== null && $this->cache->put($cacheKey, ['checksum' => $pinnedRegistry->checksum, 'pageView' => $payload])) {
                    return $projection;
                }
            } catch (PageCacheWriteFailed $error) {
                // A background warm must remain retryable. A reader already has the verified page.
                if ($warmLayout !== null) {
                    throw $error;
                }
            }
        }

        return $pageView;
    }

    /**
     * Resolve shared documents once per locale for a whole warm run. The same read serves
     * menus, globals and shared sections without reloading each revision for each projection.
     *
     * @return PageLayout
     */
    private function layout(ExecutionContext $scope, Manifest $manifest, string $locale): array
    {
        $ids = $manifest->sharedDocumentIds;
        if ($ids === null && count($manifest->documents) > 1) {
            // Previously published manifests have no type index. Route targets cannot
            // distinguish a contributed route from a page generated by CompileRoutes.
            $ids = array_keys(array_diff_key($manifest->documents, $this->documentRows->latestPageRevisions($scope)));
            sort($ids, SORT_STRING);
        }

        $needed = [];
        foreach ($ids ?? [] as $id) {
            $number = $manifest->documents[$id][$locale] ?? null;
            if ($number !== null) {
                $needed[$id][$locale] = $number;
            }
        }

        $sections = $revisions = [];
        if ($needed !== []) {
            foreach ($this->documentRows->readMany($scope, $needed) as $id => $locales) {
                $revision = $locales[$locale] ?? null;
                if ($revision === null) {
                    continue;
                }
                if ($revision->body instanceof SectionBody && $revision->kind === NodeKind::Section) {
                    $sections[$id] = $revision->body->values;
                } else {
                    $revisions[$id] = $revision;
                }
            }
        }

        $aliases = [];
        $uuids = [];
        foreach (array_keys($manifest->documents) as $docKey) {
            $docKeyStr = strval($docKey);
            if (Str::isUuid($docKeyStr)) {
                $uuids[strtolower($docKeyStr)] = $docKeyStr;
            }
        }
        foreach ($revisions as $rev) {
            if ($rev->body instanceof MenuBody) {
                foreach ($rev->body->items as $item) {
                    if ($item->targetNodeId !== null && Str::isUuid($item->targetNodeId)) {
                        $uuids[strtolower($item->targetNodeId)] = $item->targetNodeId;
                    }
                    foreach ($item->children as $child) {
                        if ($child->targetNodeId !== null && Str::isUuid($child->targetNodeId)) {
                            $uuids[strtolower($child->targetNodeId)] = $child->targetNodeId;
                        }
                    }
                }
            }
        }
        foreach ($sections as $vals) {
            $preset = $vals['preset'] ?? null;
            if (is_string($preset) && Str::isUuid($preset)) {
                $uuids[strtolower($preset)] = $preset;
            }
        }
        if ($uuids !== []) {
            $mapped = $this->documentRows->handles($scope, array_values($uuids));
            $manifestKeys = array_fill_keys(array_map(strval(...), array_keys($manifest->documents)), true);
            foreach ($mapped as $uuid => $handle) {
                $lower = strtolower($uuid);
                if (isset($manifestKeys[$uuid])) {
                    $aliases[$lower] = $uuid;
                    $aliases[$handle] = $uuid;
                }
            }
            foreach ($uuids as $lower => $raw) {
                if (isset($aliases[$lower])) {
                    continue;
                }
                $handle = $mapped[$raw] ?? $mapped[$lower] ?? null;
                if ($handle !== null && isset($manifestKeys[$handle])) {
                    $aliases[$lower] = $handle;
                }
            }
        }

        return [
            'sections' => EffectiveValuesResolver::resolveSectionsForLocale($sections, $aliases),
            'menu' => $revisions === [] ? [] : $this->assembler->buildPinnedMenus($manifest, $locale, $revisions, $aliases),
            'globals' => $this->assembler->buildPinnedGlobals($revisions),
            'grants' => $this->mediaFilter->grantsByNode($manifest, $locale),
        ];
    }

    private function resolveRelease(string $releaseId): ?BlockRegistry
    {
        if ($this->releaseStore instanceof ReleaseStore) {
            if ($this->releaseStore->isInvalidated($releaseId)) {
                return null;
            }
            $found = $this->releaseStore->find($releaseId, $this->registry);
            if ($found instanceof BlockRegistry) {
                return $found;
            }
        }

        return $this->registry->releaseId === $releaseId ? $this->registry : null;
    }
}
