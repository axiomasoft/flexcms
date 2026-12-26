<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;
use FlexCMS\Publication\Internal\InMemoryPageCache;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Contracts\SiteDirectory;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * Single-head public page query (C2/C4/C5/C6/T13):
 * - Validates bound SiteScope, Viewer, and active site/module context on entry.
 * - Captures pub_heads ONCE per request and holds immutable manifest, release, and revisions.
 * - Delegates block planning to PageBlockHydrator, live media checks to
 *   MediaGrantVisibilityFilter, and response assembly to PageResponseAssembler.
 */
final class ResolvePage
{
    private readonly PageBlockHydrator $hydrator;

    private readonly MediaGrantVisibilityFilter $mediaFilter;

    private readonly PageResponseAssembler $assembler;

    public function __construct(
        private readonly GenerationRepository $generations,
        private readonly DocumentRepository $documentRows,
        private readonly BlockRegistry $registry,
        private readonly PageCache $cache,
        private readonly ResolveField $resolveField = new ResolveField,
        private readonly ?ExtensionGate $extensionGate = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer,
        private readonly ?ReleaseStore $releaseStore = null,
        private readonly ?CollectPageReferences $collectReferences = null,
        private readonly ?FieldPolicy $fieldPolicy = null,
        private readonly ?BlockSnapshotRegistry $snapshotRegistry = null,
    ) {
        $this->mediaFilter = new MediaGrantVisibilityFilter($this->generations);
        $this->hydrator = new PageBlockHydrator(
            documentRows: $this->documentRows,
            resolveField: $this->resolveField,
            extensionGate: $this->extensionGate,
            fieldPolicy: $this->fieldPolicy,
        );
        $this->assembler = new PageResponseAssembler($this->documentRows, $this->mediaFilter);
    }

    public function handle(SiteScope $scope, Viewer $viewer, PageRequest $request): PageView
    {
        $this->authorizer->assertPublicReadContext($scope, $viewer);

        $baseHeaders = ['Cache-Control' => 'private, no-store'];

        try {
            $norm = CompileRoutes::normalizeRequestPath($request->rawUri);
        } catch (PublicationException $e) {
            return new PageView(status: $e->httpStatus, code: $e->errorCode, headers: $baseHeaders);
        }

        $normalizedPath = $norm['normalized'];

        try {
            $head = $this->generations->head($scope);
        } catch (QueryException|PDOException) {
            return new PageView(status: 503, code: 'head_unverified', headers: $baseHeaders);
        }

        if ($head->generation === null) {
            return new PageView(status: 404, code: 'not_published', headers: $baseHeaders);
        }

        $pinnedGen = $head->generation;

        try {
            $manifest = $this->generations->load($scope, $head);
            if ($manifest === null) {
                return new PageView(
                    status: 404,
                    code: 'not_found',
                    headers: $baseHeaders,
                    generation: $pinnedGen,
                    generationLabel: 'g'.$pinnedGen,
                );
            }
            $supportedLocales = $manifest->supportedLocales !== [] ? $manifest->supportedLocales : ['ru', 'en'];
            $locale = CompileRoutes::detectLocale($normalizedPath, $scope->locale, $supportedLocales);
            $route = $this->generations->resolveRoute($scope, $locale, $normalizedPath, $pinnedGen);
            $canonicalDomain = $manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : $this->resolveCanonicalDomain($scope);
            $domainAliases = $this->resolveDomainAliases($scope, $manifest, $canonicalDomain);
        } catch (QueryException|PDOException) {
            return new PageView(status: 503, code: 'head_unverified', headers: $baseHeaders);
        }

        if ($route === null) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        if ($route['kind'] === 'gone') {
            return new PageView(
                status: 410,
                code: 'gone',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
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
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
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
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
                owner: $route['owner'],
                target: $route['target'],
                location: $location,
            );
        }

        $canonicalPath = CompileRoutes::encodeCanonicalPath($normalizedPath);
        $canonicalUrl = 'https://'.$canonicalLower.$canonicalPath;

        if ($route['owner'] !== 'cms.content') {
            return new PageView(
                status: 200,
                code: 'ok',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
                owner: $route['owner'],
                target: $route['target'],
                canonical: $canonicalUrl,
                canonicalPath: $canonicalPath,
            );
        }

        $pinnedRegistry = $this->resolveRelease($manifest->release);
        if ($pinnedRegistry === null) {
            return new PageView(
                status: 503,
                code: 'release_unavailable',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $expectedChecksum = $manifest->assets['registryChecksum'] ?? null;
        if (is_string($expectedChecksum) && $expectedChecksum !== '' && ! hash_equals($expectedChecksum, $pinnedRegistry->checksum)) {
            return new PageView(
                status: 503,
                code: 'release_checksum_mismatch',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $nodeId = $route['target'];
        $pageRevNum = $manifest->nodes[$nodeId][$locale] ?? null;
        if ($pageRevNum === null) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $releaseDigest = is_string($manifest->assets['releaseDigest'] ?? null)
            ? $manifest->assets['releaseDigest']
            : hash('sha256', $manifest->release);
        $themeDigest = is_string($manifest->assets['themeDigest'] ?? null)
            ? $manifest->assets['themeDigest']
            : hash('sha256', $manifest->theme);

        $cacheKey = InMemoryPageCache::buildKey(
            scope: $scope,
            locale: $locale,
            generation: $pinnedGen,
            releaseDigest: $releaseDigest,
            themeDigest: $themeDigest,
            nodeId: $nodeId,
            representation: $request->representation !== '' ? $request->representation : 'page_v1',
            contractVersion: 1,
        );
        $cachedEntry = $this->cache->get($cacheKey);
        $cacheHit = $cachedEntry !== null && ($cachedEntry['generation'] ?? null) === $pinnedGen;

        $pageRev = $this->documentRows->read($scope, new RevisionKey(new DocumentKey($scope, $nodeId, $locale), (int) $pageRevNum));
        if (! $pageRev->body instanceof PageBody) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $resolvedSections = $this->hydrator->loadPinnedResolvedSections($scope, $manifest, $locale);
        $grantsByPlacement = $this->mediaFilter->indexManifestGrantsByPlacement($manifest);
        $themeDefaults = $manifest->themeDefaults !== []
            ? $manifest->themeDefaults
            : EffectiveValuesResolver::resolveThemeDefaults($pinnedRegistry, $manifest->theme);

        $snapshotRegistry = $this->snapshotRegistry;
        if ($snapshotRegistry === null && function_exists('app') && app()->bound(BlockSnapshotRegistry::class)) {
            $snapshotRegistry = app(BlockSnapshotRegistry::class);
        }

        $planned = $this->hydrator->plan(
            scope: $scope,
            viewer: $viewer,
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

        $assembled = $this->assembler->assembleBlocks(
            scope: $scope,
            viewer: $viewer,
            manifest: $manifest,
            locale: $locale,
            nodeId: $nodeId,
            canonicalPath: $canonicalPath,
            orderedEntries: $planned['orderedEntries'],
            collected: $collected,
            grantsByPlacement: $grantsByPlacement,
            snapshotRegistry: $snapshotRegistry,
        );

        $menuLinks = $this->assembler->buildPinnedMenus($scope, $manifest, $locale);

        if (! $cacheHit) {
            $this->cache->put($cacheKey, [
                'generation' => $pinnedGen,
                'manifestHash' => $manifest->manifestHash,
                'nodeId' => $nodeId,
                'locale' => $locale,
                'revision' => $pageRevNum,
                'normalizedPath' => $normalizedPath,
                'theme' => $manifest->theme,
                'release' => $manifest->release,
            ]);
        }

        return new PageView(
            status: 200,
            code: 'ok',
            headers: $baseHeaders,
            generation: $pinnedGen,
            generationLabel: 'g'.$pinnedGen,
            manifestHash: $manifest->manifestHash,
            nodeId: $nodeId,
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
            cacheHit: $cacheHit,
            closedFields: $planned['closedFields'],
            pinnedManifestAssets: $manifest->assets,
        );
    }

    private function resolveRelease(string $releaseId): ?BlockRegistry
    {
        $store = $this->releaseStore ?? (app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null) {
            $found = $store->find($releaseId, $this->registry);
            if ($found !== null) {
                return $found;
            }
        }

        return $this->registry->releaseId === $releaseId ? $this->registry : null;
    }

    private function resolveCanonicalDomain(SiteScope $scope): string
    {
        return app(SiteDirectory::class)->canonicalDomain($scope, $this->generations->db()) ?? 'site.test';
    }

    /** @return list<string> */
    private function resolveDomainAliases(SiteScope $scope, Manifest $manifest, string $canonicalDomain): array
    {
        $canonicalLower = strtolower($canonicalDomain);
        $dbHosts = app(SiteDirectory::class)->domainHosts($scope, $this->generations->db());

        $aliases = [];
        foreach ([...$manifest->domainAliases, ...$dbHosts] as $host) {
            if (is_string($host)) {
                $lower = strtolower($host);
                if ($lower !== '' && $lower !== $canonicalLower) {
                    $aliases[] = $lower;
                }
            }
        }

        return array_values(array_unique($aliases));
    }
}
