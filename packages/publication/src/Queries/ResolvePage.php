<?php

declare(strict_types=1);

namespace Flex\Publication\Queries;

use Closure;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Data\AccessDecision;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Editing\ResolveField;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Publication\BlockSnapshotRegistry;
use Flex\Publication\Contracts\ExtensionGate;
use Flex\Publication\Contracts\FieldPolicy;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\ContentBridge;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\InMemoryPageCache;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Publication\Internal\ScopeContext;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Render\Data\BlockRegistry;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * Single-head public page query — sole source of truth for PHP, Blade, and HTTP API v1
 * (0 internal HTTP calls). Always reads `pub_release_heads` directly on origin.
 */
final class ResolvePage
{
    private readonly ?PageBlockHydrator $hydrator;

    private readonly MediaGrantVisibilityFilter $mediaFilter;

    private readonly ?PageResponseAssembler $assembler;

    /**
     * @param  ?(Closure(ExecutionContext, string, string, int): ?array<string, mixed>)  $revisionLoader
     */
    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly ?DocumentRepository $documentRows = null,
        private readonly ?BlockRegistry $registry = null,
        private readonly ?PageCache $cache = null,
        private readonly ResolveField $resolveField = new ResolveField,
        private readonly ?ExtensionGate $extensionGate = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer,
        private readonly ?ReleaseStore $releaseStore = null,
        private readonly ?CollectPageReferences $collectReferences = null,
        private readonly ?FieldPolicy $fieldPolicy = null,
        private readonly ?BlockSnapshotRegistry $snapshotRegistry = null,
        private readonly ?Closure $revisionLoader = null,
        private readonly ?AccessChecker $accessChecker = null,
        private readonly ?RedirectManager $redirects = null,
    ) {
        $this->mediaFilter = new MediaGrantVisibilityFilter;
        if ($this->documentRows instanceof DocumentRepository) {
            $this->hydrator = new PageBlockHydrator(
                documentRows: $this->documentRows,
                resolveField: $this->resolveField,
                extensionGate: $this->extensionGate,
                fieldPolicy: $this->fieldPolicy,
            );
            $this->assembler = new PageResponseAssembler($this->documentRows, $this->mediaFilter);
        } else {
            $this->hydrator = null;
            $this->assembler = null;
        }
    }

    /**
     * Executes page resolution through `core/operations` (`LocalOperationExecutor`)
     * enforcing default-deny authorization even in `ExecutionMode::LocalFastRead`.
     *
     * @param  ?(Closure(OperationContext, string, string): AccessDecision)  $policy
     * @return array{decision: AccessDecision, status: int, data: array<string, mixed>|null, error: string|null, view: ?PageView}
     */
    public function executeOperation(
        ExecutionContext $ctx,
        OperationContext $opCtx,
        PageRequest $request,
        ?LocalOperationExecutor $executor = null,
        ?Closure $policy = null,
    ): array {
        $checker = $this->accessChecker ?? (function_exists('app') && app()->bound(AccessChecker::class) ? app(AccessChecker::class) : null);
        $exec = $executor ?? new LocalOperationExecutor($checker);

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

        return [
            'decision' => $result['decision'],
            'status' => $resolvedView instanceof PageView ? $resolvedView->status : $result['status'],
            'data' => $result['data'],
            'error' => $result['error'],
            'view' => $resolvedView,
        ];
    }

    public function handle(object $scope, ?object $viewer, PageRequest $request): PageView
    {
        $ctx = ScopeContext::from($scope);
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
            $supportedLocales = $manifest->supportedLocales !== [] ? $manifest->supportedLocales : ['ru', 'en'];
            $locale = CompileRoutes::detectLocale($normalizedPath, $ctx->locale, $supportedLocales);
            $route = $this->releases->resolveRoute($ctx, $locale, $normalizedPath, $pinnedRel);
            $canonicalDomain = $manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : 'site.test';
            if ($manifest->domainAliases === []) {
                $domainAliases = [];
            } else {
                $canonicalLowerTmp = strtolower($canonicalDomain);
                $domainAliases = array_values(array_unique(array_filter(
                    array_map('strtolower', $manifest->domainAliases),
                    static fn (string $h): bool => $h !== '' && $h !== $canonicalLowerTmp,
                )));
            }
        } catch (QueryException|PDOException) {
            return new PageView(status: 503, code: 'head_unverified', headers: $baseHeaders);
        }

        if ($route === null) {
            try {
                $redirects = $this->redirects ?? (function_exists('app') && app()->bound(RedirectManager::class) ? app(RedirectManager::class) : null);
                if ($redirects instanceof RedirectManager) {
                    $manual = $redirects->match($ctx, $normalizedPath, $locale);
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
                                ? 'https://'.strtolower($canonicalDomain).$manual['targetPath']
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

        $docId = $route['target'];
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

        // Clean-slate v2 direct revision loader path (cms_revisions JSON documents, zero legacy DocumentRows dependency).
        if ($this->revisionLoader instanceof Closure || ! $this->documentRows instanceof DocumentRepository || ! $this->registry instanceof BlockRegistry) {
            $execCtx = $ctx->toExecutionContext();
            $docPayload = $this->revisionLoader instanceof Closure
                ? ($this->revisionLoader)($execCtx, $docId, $locale, $pageRevNum)
                : $this->loadRevisionDocumentFromDb($execCtx, $docId, $locale, $pageRevNum);

            if ($docPayload === null) {
                return new PageView(
                    status: 404,
                    code: 'not_found',
                    headers: $baseHeaders,
                    generation: $pinnedRel,
                    generationLabel: 'r'.$pinnedRel,
                );
            }

            $seo = [];
            if (is_array($docPayload['seo'] ?? null)) {
                foreach ($docPayload['seo'] as $sk => $sv) {
                    $seo[(string) $sk] = $sv;
                }
            }
            $blocks = [];
            if (is_array($docPayload['slots'] ?? null)) {
                foreach ($docPayload['slots'] as $slotItems) {
                    if (! is_array($slotItems)) {
                        continue;
                    }
                    foreach ($slotItems as $item) {
                        if (! is_array($item)) {
                            continue;
                        }
                        $blocks[] = [
                            'instance' => is_string($item['instance'] ?? null) ? $item['instance'] : '',
                            'type' => is_string($item['type'] ?? null) ? $item['type'] : '',
                            'schemaVersion' => is_int($item['schemaVersion'] ?? null) ? $item['schemaVersion'] : 1,
                            'variant' => is_string($item['variant'] ?? null) ? $item['variant'] : 'default',
                            'status' => 'ok',
                            'fallbackActive' => false,
                            'data' => is_array($item['overrides'] ?? null) ? $item['overrides'] : [],
                        ];
                    }
                }
            }

            return new PageView(
                status: 200,
                code: 'ok',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
                manifestHash: $manifest->manifestHash,
                nodeId: $docId,
                locale: $locale,
                revision: $pageRevNum,
                revisionLabel: 'r'.$pageRevNum,
                owner: $route['owner'],
                target: $docId,
                canonical: $canonicalUrl,
                canonicalPath: $canonicalPath,
                seo: $seo,
                release: $manifest->release,
                theme: $manifest->theme,
                blocks: $blocks,
                pinnedManifestAssets: $manifest->assets,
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

        $releaseDigest = is_string($manifest->assets['releaseDigest'] ?? null)
            ? $manifest->assets['releaseDigest']
            : hash('sha256', $manifest->release);
        $themeDigest = is_string($manifest->assets['themeDigest'] ?? null)
            ? $manifest->assets['themeDigest']
            : hash('sha256', $manifest->theme);

        $cacheKey = InMemoryPageCache::buildKey(
            scope: $ctx,
            locale: $locale,
            releaseNo: $pinnedRel,
            releaseDigest: $releaseDigest,
            themeDigest: $themeDigest,
            documentId: $docId,
            representation: $request->representation !== '' ? $request->representation : 'page_v1',
            contractVersion: 1,
        );
        $cachedEntry = $this->cache?->get($cacheKey);
        if (
            $cachedEntry !== null
            && ($cachedEntry['releaseNo'] ?? null) === $pinnedRel
            && ($cachedEntry['manifestHash'] ?? null) === $manifest->manifestHash
            && ($cachedEntry['pageView'] ?? null) instanceof PageView
        ) {
            $cachedView = $cachedEntry['pageView'];

            return new PageView(
                status: $cachedView->status,
                code: $cachedView->code,
                headers: $baseHeaders,
                generation: $cachedView->generation,
                generationLabel: $cachedView->generationLabel,
                manifestHash: $cachedView->manifestHash,
                nodeId: $cachedView->nodeId,
                locale: $cachedView->locale,
                revision: $cachedView->revision,
                revisionLabel: $cachedView->revisionLabel,
                owner: $cachedView->owner,
                target: $cachedView->target,
                location: $cachedView->location,
                canonical: $cachedView->canonical,
                canonicalPath: $cachedView->canonicalPath,
                seo: $cachedView->seo,
                menu: $cachedView->menu,
                release: $cachedView->release,
                theme: $cachedView->theme,
                blocks: $cachedView->blocks,
                entities: $cachedView->entities,
                presentations: $cachedView->presentations,
                pinnedRegistry: $pinnedRegistry,
                cacheKey: $cacheKey,
                cacheHit: true,
                closedFields: $cachedView->closedFields,
                pinnedManifestAssets: $cachedView->pinnedManifestAssets,
                globals: $cachedView->globals,
            );
        }

        $pageRev = ContentBridge::readRevision($this->documentRows, $scope, new RevisionKey(ContentBridge::documentKey($scope, $docId, $locale), $pageRevNum));
        if (! $pageRev->body instanceof PageBody) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedRel,
                generationLabel: 'r'.$pinnedRel,
            );
        }

        $hydrator = $this->hydrator ?? new PageBlockHydrator($this->documentRows, $this->resolveField, $this->extensionGate, $this->fieldPolicy);
        $assembler = $this->assembler ?? new PageResponseAssembler($this->documentRows, $this->mediaFilter);

        $resolvedSections = $hydrator->loadPinnedResolvedSections($scope, $manifest, $locale);
        $grantsByPlacement = $this->mediaFilter->indexManifestGrantsByPlacement($manifest);
        $themeDefaults = $manifest->themeDefaults !== []
            ? $manifest->themeDefaults
            : EffectiveValuesResolver::resolveThemeDefaults($pinnedRegistry, $manifest->theme);

        $snapshotRegistry = $this->snapshotRegistry;
        if (! $snapshotRegistry instanceof BlockSnapshotRegistry && function_exists('app') && app()->bound(BlockSnapshotRegistry::class)) {
            $snapshotRegistry = app(BlockSnapshotRegistry::class);
        }

        $planned = $hydrator->plan(
            scope: $scope,
            viewer: $viewer ?? new \stdClass,
            manifest: $manifest,
            body: $pageRev->body,
            pinnedRegistry: $pinnedRegistry,
            resolvedSections: $resolvedSections,
            lockedByInstance: $manifest->lockedValues,
            themeDefaults: $themeDefaults,
            snapshotRegistry: $snapshotRegistry,
        );

        $collected = ['placements' => [], 'entities' => []];
        if ($planned['referenceInputs'] !== []) {
            $collector = $this->collectReferences ?? new CollectPageReferences($snapshotRegistry);
            $collected = $collector->collect($scope, $viewer, $manifest, $planned['referenceInputs']);
        }

        $assembled = $assembler->assembleBlocks(
            scope: $scope,
            viewer: $viewer ?? new \stdClass,
            manifest: $manifest,
            locale: $locale,
            nodeId: $docId,
            canonicalPath: $canonicalPath,
            orderedEntries: $planned['orderedEntries'],
            collected: $collected,
            grantsByPlacement: $grantsByPlacement,
            snapshotRegistry: $snapshotRegistry,
        );

        $menuLinks = $assembler->buildPinnedMenus($scope, $manifest, $locale);
        $globals = $assembler->buildPinnedGlobals($scope, $manifest, $locale);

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
            menu: $menuLinks,
            release: $manifest->release,
            theme: $manifest->theme,
            blocks: $assembled['blocks'],
            entities: $assembled['entities'],
            presentations: $assembled['presentations'],
            pinnedRegistry: $pinnedRegistry,
            cacheKey: $cacheKey,
            cacheHit: false,
            closedFields: $planned['closedFields'],
            pinnedManifestAssets: $manifest->assets,
            globals: $globals,
        );

        if ($this->cache instanceof PageCache && $this->isSafeToCacheView($pageView, $grantsByPlacement, $docId, $locale)) {
            $this->cache->put($cacheKey, [
                'releaseNo' => $pinnedRel,
                'manifestHash' => $manifest->manifestHash,
                'documentId' => $docId,
                'locale' => $locale,
                'revision' => $pageRevNum,
                'normalizedPath' => $normalizedPath,
                'theme' => $manifest->theme,
                'release' => $manifest->release,
                'pageView' => $pageView,
            ]);
        }

        return $pageView;
    }

    /** @return ?array<string, mixed> */
    private function loadRevisionDocumentFromDb(ExecutionContext $ctx, string $docId, string $locale, int $revision): ?array
    {
        $row = $this->releases->db()->selectOne(
            'SELECT document FROM cms_revisions WHERE installation_id = ? AND site_id = ? AND document_id = ? AND locale = ? AND revision = ?',
            [$ctx->installationId, $ctx->scope->scopeId, strtolower($docId), $locale, $revision],
        );
        if (! is_object($row) || ! property_exists($row, 'document') || ! is_string($row->document)) {
            return null;
        }
        $decoded = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return null;
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $grantsByPlacement */
    private function isSafeToCacheView(PageView $view, array $grantsByPlacement, string $nodeId, string $locale): bool
    {
        if ($view->closedFields !== []) {
            return false;
        }
        foreach ($grantsByPlacement as $key => $_) {
            if (str_starts_with($key, "{$locale}|{$nodeId}|")) {
                return false;
            }
        }
        foreach ($view->blocks as $block) {
            if (
                ($block['status'] ?? 'ok') !== 'ok'
                || ($block['fallbackActive'] ?? false) === true
                || ($block['dynamic'] ?? false) === true
                || ($block['revocable'] ?? false) === true
                || ($block['cacheable'] ?? true) === false
            ) {
                return false;
            }
            $type = strtolower((string) ($block['type'] ?? ''));
            foreach (['forms.', 'store.', 'shop.', 'commerce.', 'cart.', 'checkout.', 'chat.', 'pickup.'] as $prefix) {
                if (str_starts_with($type, $prefix)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function resolveRelease(string $releaseId): ?BlockRegistry
    {
        $store = $this->releaseStore ?? (function_exists('app') && app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null) {
            $found = $store->find($releaseId, $this->registry);
            if ($found !== null) {
                return $found;
            }
        }

        return $this->registry?->releaseId === $releaseId ? $this->registry : null;
    }
}
