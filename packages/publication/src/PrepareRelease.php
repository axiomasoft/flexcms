<?php

declare(strict_types=1);

namespace Flex\Publication;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\CatalogRouteAdapter;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Contracts\SnapshotVerifier;
use Flex\Publication\Data\BeforeAfter;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\RouteContributions;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\CanonicalJson;
use Flex\Publication\Internal\ContentBridge;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\PublicationMediaVerifier;
use Flex\Publication\Internal\PublicationSnapshotBuilder;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Publication\Internal\ScopeContext;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ThemeSelection;
use Flex\Render\Themes\BuildLayers;

/**
 * Prepares a deterministic, verified ReleaseCandidate outside any write transaction.
 * Never modifies `pub_release_heads`.
 */
class PrepareRelease
{
    private readonly PublicationMediaVerifier $mediaVerifier;

    private readonly PublicationSnapshotBuilder $snapshotBuilder;

    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly DocumentRepository $documentRows,
        private readonly CompareImpact $compareImpact,
        private readonly CompileRoutes $compileRoutes,
        private readonly ValidateDocument $validateDocument,
        private readonly BlockRegistry $registry,
        private readonly CandidateStore $candidates,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer,
        private readonly CollectReferences $collectReferences = new CollectReferences,
        private readonly BuildLayers $buildLayers = new BuildLayers,
        private readonly ?SnapshotVerifier $snapshotVerifier = null,
        private readonly ?ReleaseStore $releaseStore = null,
    ) {
        $this->mediaVerifier = new PublicationMediaVerifier;
        $this->snapshotBuilder = new PublicationSnapshotBuilder($this->collectReferences, $this->snapshotVerifier);
    }

    /**
     * Clean-slate v2 candidate preparation directly from ExecutionContext + revision document arrays.
     * Never writes to `pub_release_heads`.
     *
     * @param  array<string, array<string, array{revision: int, document: array<string, mixed>, kind?: string, slug?: string, parentId?: ?string, seo?: array<string, mixed>}>>  $documents
     * @param  list<string>  $placements
     * @param  list<Data\RouteContribution>  $routeContributions
     * @param  list<array{path: string, locale: string, owner: string, target: string}>  $goneEntries
     * @param  list<string>  $supportedLocales
     */
    public function prepareFromDocuments(
        ExecutionContext $ctx,
        string $ownerId,
        ?int $baseReleaseNo,
        array $documents,
        array $placements = [],
        array $routeContributions = [],
        array $goneEntries = [],
        string $canonicalDomain = 'site.test',
        array $supportedLocales = ['ru', 'en'],
        string $theme = 'agency',
        string $release = 'b1',
        string $sessionId = 'default',
        string $purpose = 'publish',
        int $ttlSeconds = 600,
    ): ReleaseCandidate {
        $head = $this->releases->head($ctx);
        if ($head->releaseNo !== $baseReleaseNo) {
            throw new PublicationException(
                'stale_base_release_no',
                409,
                sprintf('Expected base release %s but active head is %s.', $baseReleaseNo ?? 'null', $head->releaseNo ?? 'null'),
                ['expectedBase' => $baseReleaseNo, 'actualHead' => $head->releaseNo],
            );
        }

        $activeManifest = $head->releaseNo !== null ? $this->releases->load($ctx, $head) : null;
        $nextReleaseNo = ($head->releaseNo ?? 0) + 1;

        $docRevMap = [];
        $revisionHashes = [];
        $pageEntries = [];
        $docIds = array_keys($documents);
        sort($docIds, SORT_STRING);
        foreach ($docIds as $docId) {
            $normId = strtolower($docId);
            $locales = array_keys($documents[$docId]);
            sort($locales, SORT_STRING);
            foreach ($locales as $locale) {
                $entry = $documents[$docId][$locale];
                $docRevMap[$normId][$locale] = $entry['revision'];
                $docJson = json_encode($entry['document'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $revisionHashes[$normId][$locale] = hash('sha256', $docJson);
                $kind = $entry['kind'] ?? 'page';
                if ($kind === 'page') {
                    $slug = $entry['slug'] ?? (is_string($entry['document']['slug'] ?? null) ? $entry['document']['slug'] : 'home');
                    $seo = $entry['seo'] ?? (is_array($entry['document']['seo'] ?? null) ? $entry['document']['seo'] : []);
                    $seoMap = [];
                    foreach ($seo as $sk => $sv) {
                        $seoMap[(string) $sk] = $sv;
                    }
                    $parentId = $entry['parentId'] ?? null;
                    $pageEntries[$normId][$locale] = [
                        'slug' => $slug,
                        'parentId' => $parentId,
                        'seo' => $seoMap,
                    ];
                }
            }
        }

        $impact = $this->compareImpact->analyzeRelease(
            ctx: $ctx,
            beforeDocs: [],
            afterDocs: $documents,
            verifyMultiset: true,
            connection: $this->releases->db(),
            baseReleaseNo: $head->releaseNo,
        );

        $routeMap = $this->compileRoutes->compileDocumentRoutes(
            scope: $ctx,
            pages: $pageEntries,
            contributions: new RouteContributions(
                canonicalDomain: $canonicalDomain,
                entries: $routeContributions,
                goneEntries: $goneEntries,
                previousRoutes: $activeManifest instanceof Manifest ? $activeManifest->routes : [],
                supportedLocales: $supportedLocales,
                releaseNo: $nextReleaseNo,
            ),
        );

        sort($placements, SORT_STRING);
        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: $nextReleaseNo,
            baseReleaseNo: $head->releaseNo,
            release: $release,
            theme: $theme,
            documents: $docRevMap,
            routes: $routeMap->entries,
            placements: array_values(array_unique($placements)),
            domainAliases: $routeMap->domainAliases,
            canonicalDomain: $routeMap->canonicalDomain,
            supportedLocales: $supportedLocales,
        );

        $candidateId = 'manifest-'.substr(CanonicalJson::hash([$manifest->manifestHash, $impact->impactHash]), 0, 16).'-r'.$nextReleaseNo;
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-r'.$nextReleaseNo;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $scopeCtx = ScopeContext::from($ctx);

        $candidate = new ReleaseCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: $scopeCtx,
            ownerId: $ownerId,
            permissionVersion: hash('sha256', $ownerId.':'.$ctx->scope->scopeId),
            release: $release,
            theme: $theme,
            baseReleaseNo: $head->releaseNo,
            nextReleaseNo: $nextReleaseNo,
            changeSet: new ChangeSet(
                baseGeneration: $head->releaseNo,
                revisions: $docRevMap,
                theme: $theme,
                release: $release,
                purpose: $purpose,
                routeContributions: $routeContributions,
                goneEntries: $goneEntries,
                canonicalDomain: $canonicalDomain,
                supportedLocales: $supportedLocales,
            ),
            manifest: $manifest,
            impact: $impact,
            routeMap: $routeMap,
            inputHash: self::computeInputHash($scopeCtx, $purpose, $head->releaseNo, $docRevMap, $impactRef, $candidateId),
            preparedAt: $now,
            expiresAt: $now->modify("+{$ttlSeconds} seconds"),
            sessionId: $sessionId,
            revisionHashes: $revisionHashes,
        );

        $this->candidates->put($candidate);

        return $candidate;
    }

    public function handle(
        object $scope,
        object $viewer,
        ChangeSet $changeSet,
        string $sessionId = 'default',
        int $ttlSeconds = 600,
    ): ReleaseCandidate {
        $ctx = ScopeContext::from($scope);
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'publish');
        $permVersion = $this->authorizer->snapshotPermissionVersion($scope, $viewer, 'publish');

        $releaseInfo = $this->verifyReleaseAndTheme($scope, $changeSet->release, $changeSet->theme);
        /** @var BlockRegistry $pinnedRegistry */
        $pinnedRegistry = $releaseInfo['registry'];

        $head = $this->releases->head($scope);
        if ($head->releaseNo !== $changeSet->baseReleaseNo) {
            throw new PublicationException('stale_base_release_no', 409, sprintf('Expected base release %s but active head is %s.', $changeSet->baseReleaseNo ?? 'null', $head->releaseNo ?? 'null'), ['expectedBase' => $changeSet->baseReleaseNo, 'actualHead' => $head->releaseNo]);
        }

        $activeManifest = $head->releaseNo !== null ? $this->releases->load($scope, $head) : null;
        $nextReleaseNo = ($head->releaseNo ?? 0) + 1;

        $beforeDocMap = $activeManifest instanceof Manifest ? $activeManifest->documents : [];
        $afterDocMap = $beforeDocMap;
        $explicitRevisionsMap = $changeSet->normalizedRevisions();
        foreach ($explicitRevisionsMap as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $afterDocMap[$nodeId][$locale] = $revNum;
            }
        }
        foreach ($changeSet->withdrawals as $nodeId => $locales) {
            foreach ($locales as $locale => $expected) {
                if (($beforeDocMap[$nodeId][$locale] ?? null) !== $expected || isset($explicitRevisionsMap[$nodeId][$locale]) || ! in_array($changeSet->purpose, ['publish', 'rollback'], true)) {
                    throw new PublicationException('invalid_withdrawal', 409);
                }
                unset($afterDocMap[$nodeId][$locale]);
                if ($afterDocMap[$nodeId] === []) {
                    unset($afterDocMap[$nodeId]);
                }
            }
        }
        if ($afterDocMap === [] && $beforeDocMap === []) {
            throw new PublicationException('empty_candidate', 422, 'Release candidate has no revisions.');
        }

        $beforeRevs = $this->loadRevisions($scope, $beforeDocMap);
        $afterRevs = $this->loadRevisions($scope, $afterDocMap);

        $explicitRevisionObjects = [];
        foreach ($changeSet->withdrawals as $nodeId => $locales) {
            foreach ($locales as $locale => $_expected) {
                $explicitRevisionObjects[] = $beforeRevs[$nodeId][$locale];
            }
        }
        foreach ($explicitRevisionsMap as $nodeId => $locales) {
            foreach ($locales as $locale => $_revNum) {
                if (isset($afterRevs[$nodeId][$locale])) {
                    $explicitRevisionObjects[] = $afterRevs[$nodeId][$locale];
                }
            }
        }
        if ($explicitRevisionObjects !== []) {
            $this->authorizer->assertDocumentsAllowed($scope, $viewer, $explicitRevisionObjects, 'publish');
        }

        $revisionHashes = [];
        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                $revisionHashes[$nodeId][$locale] = $rev->documentHash;
            }
        }

        $effectiveThemeDefaults = EffectiveValuesResolver::resolveThemeDefaults($pinnedRegistry, $changeSet->theme, $changeSet->themeDefaultsByBlock);
        $effectiveLocked = $changeSet->lockedValuesByInstance !== []
            ? EffectiveValuesResolver::normalizeNestedMap($changeSet->lockedValuesByInstance)
            : ($activeManifest instanceof Manifest ? $activeManifest->lockedValues : []);

        $sharedValuesByLocale = [];
        foreach (EffectiveValuesResolver::resolveSectionsFromRevisions($afterRevs) as $locale => $secMap) {
            foreach ($secMap as $secId => $entry) {
                $sharedValuesByLocale[$locale][$secId] = $entry['values'];
            }
        }

        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                try {
                    ContentBridge::validateDocument($this->validateDocument, $scope, $viewer, $rev->toDraftDocument(0), $sharedValuesByLocale[$locale] ?? [], $effectiveLocked, $effectiveThemeDefaults);
                } catch (ContentException $e) {
                    throw new PublicationException($e->errorCode, $e->httpStatus, "Validation failed for {$nodeId} ({$locale}): {$e->getMessage()}", ['nodeId' => $nodeId, 'locale' => $locale], $e);
                }
            }
        }

        $this->compareImpact->validateGraphIntegrity($afterRevs);

        $manifestPlacements = $this->mediaVerifier->verify($scope, $afterRevs, $changeSet->grants, $activeManifest);
        $builtSnapshots = $this->snapshotBuilder->build($scope, $viewer, $changeSet, $afterRevs, $activeManifest, $releaseInfo, $manifestPlacements);

        $impact = $this->compareImpact->handle($scope, $viewer, new BeforeAfter(
            baseGeneration: $head->releaseNo,
            beforeRevisions: $beforeRevs,
            afterRevisions: $afterRevs,
            lockedValuesByInstance: $effectiveLocked,
            themeDefaultsByBlock: $effectiveThemeDefaults,
            sourceVersions: $builtSnapshots['sourceVersions'],
            verifyIndex: true,
        ));

        $affectedRevObjects = [];
        foreach ($impact->affectedPages as $ap) {
            $apNode = (string) ($ap['nodeId'] ?? '');
            $apLocale = (string) ($ap['locale'] ?? '');
            if (isset($afterRevs[$apNode][$apLocale])) {
                $affectedRevObjects[] = $afterRevs[$apNode][$apLocale];
            }
        }
        if ($affectedRevObjects !== []) {
            $this->authorizer->assertDocumentsAllowed($scope, $viewer, $affectedRevObjects, 'publish');
        }

        $canonicalDomain = $changeSet->canonicalDomain
            ?? ($activeManifest instanceof Manifest && $activeManifest->canonicalDomain !== '' ? $activeManifest->canonicalDomain : 'site.test');
        $previousRoutes = ($changeSet->preservePreviousRoutes && $activeManifest instanceof Manifest) ? $activeManifest->routes : [];
        $previousReservedSubtrees = ($changeSet->preservePreviousRoutes && $activeManifest instanceof Manifest) ? $activeManifest->reservedSubtrees : [];
        $mergedAliases = array_values(array_unique(array_map('strtolower', [
            ...($activeManifest instanceof Manifest ? $activeManifest->domainAliases : []),
            ...$changeSet->domainAliases,
        ])));
        $supportedLocales = $changeSet->supportedLocales !== []
            ? $changeSet->supportedLocales
            : ($activeManifest instanceof Manifest && $activeManifest->supportedLocales !== [] ? $activeManifest->supportedLocales : ['ru', 'en']);

        $routeMap = $this->compileRoutes->handle($scope, $afterRevs, new RouteContributions(
            canonicalDomain: $canonicalDomain,
            entries: $changeSet->routeContributions,
            reservedPrefixes: $changeSet->reservedPrefixes,
            reservedSubtrees: $changeSet->reservedSubtrees,
            goneEntries: $changeSet->goneEntries,
            previousRoutes: $previousRoutes,
            domainAliases: $mergedAliases,
            catalogAdapter: $changeSet->catalogAdapter,
            supportedLocales: $supportedLocales,
            replacedRouteOwners: $changeSet->replacedRouteOwners,
            previousReservedSubtrees: $previousReservedSubtrees,
            releaseReservedSubtrees: $changeSet->releaseReservedSubtrees,
            releaseNo: $nextReleaseNo,
        ));
        $this->validateMenuUrls($afterRevs, $routeMap);

        $catalogVerifications = [];
        if ($changeSet->catalogAdapter instanceof CatalogRouteAdapter) {
            foreach ($changeSet->routeContributions as $contrib) {
                if ($contrib->owner === 'store.catalog' && $contrib->entityId !== null && $contrib->entityType !== null) {
                    $adapterCanonical = $changeSet->catalogAdapter->findCanonical($scope, $contrib->entityType, $contrib->entityId, $contrib->locale);
                    if ($adapterCanonical !== null) {
                        $catalogVerifications["{$contrib->locale}|{$contrib->entityType}|{$contrib->entityId}"] = [
                            'entityType' => $contrib->entityType,
                            'entityId' => $contrib->entityId,
                            'locale' => $contrib->locale,
                            'canonicalSlug' => $adapterCanonical['slug'],
                        ];
                    }
                }
            }
        }

        $assets = $changeSet->assets !== [] ? $changeSet->assets : [
            'releaseId' => $pinnedRegistry->releaseId,
            'registryRelease' => $pinnedRegistry->releaseId,
            'registryChecksum' => $pinnedRegistry->checksum,
            'releaseDigest' => $releaseInfo['releaseDigest'],
            'themeDigest' => $releaseInfo['themeDigest'],
            'manifest' => $pinnedRegistry->assets->toArray(),
        ];

        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->siteId,
            locale: $ctx->locale,
            releaseNo: $nextReleaseNo,
            baseReleaseNo: $head->releaseNo,
            release: $changeSet->release,
            theme: $changeSet->theme,
            documents: $afterDocMap,
            routes: $routeMap->entries,
            snapshots: $builtSnapshots['snapshots'],
            activeExtensions: $changeSet->activeExtensions !== [] ? $changeSet->activeExtensions : ($activeManifest instanceof Manifest ? $activeManifest->activeExtensions : []),
            placements: $manifestPlacements,
            assets: $assets,
            fallbackPackages: $activeManifest instanceof Manifest ? $activeManifest->fallbackPackages : [],
            lockedValues: $effectiveLocked,
            themeDefaults: $effectiveThemeDefaults,
            reservedSubtrees: $routeMap->reservedSubtrees,
            domainAliases: $routeMap->domainAliases,
            canonicalDomain: $routeMap->canonicalDomain,
            supportedLocales: $supportedLocales,
        );

        $candidateId = 'manifest-'.substr(CanonicalJson::hash([$manifest->manifestHash, $impact->impactHash]), 0, 16).'-r'.$nextReleaseNo;
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-r'.$nextReleaseNo;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $candidate = new ReleaseCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: $ctx,
            ownerId: $principal->principalId(),
            permissionVersion: $permVersion,
            release: $changeSet->release,
            theme: $changeSet->theme,
            baseReleaseNo: $head->releaseNo,
            nextReleaseNo: $nextReleaseNo,
            changeSet: $changeSet,
            manifest: $manifest,
            impact: $impact,
            routeMap: $routeMap,
            inputHash: self::computeInputHash($ctx, $changeSet->purpose, $head->releaseNo, $explicitRevisionsMap, $impactRef, $candidateId),
            preparedAt: $now,
            expiresAt: $now->modify("+{$ttlSeconds} seconds"),
            sessionId: $sessionId,
            revisionHashes: $revisionHashes,
            fallbackPackage: null,
            catalogVerifications: $catalogVerifications,
        );

        $this->candidates->put($candidate);

        return $candidate;
    }

    /** @param array<string, array<string, int>> $revisions */
    public static function computeInputHash(object $scope, string $purpose, ?int $baseReleaseNo, array $revisions, string $impactRef, string $manifestRef): string
    {
        $ctx = ScopeContext::from($scope);

        return CanonicalJson::hash([
            'baseReleaseNo' => $baseReleaseNo,
            'impactRef' => $impactRef,
            'installationId' => $ctx->installationId,
            'manifestRef' => $manifestRef,
            'purpose' => $purpose,
            'revisions' => $revisions,
            'siteId' => $ctx->siteId,
        ]);
    }

    /** @return array{registry: BlockRegistry, releaseDigest: string, themeDigest: string, registryChecksum: string} */
    public function verifyReleaseAndTheme(object $scope, string $release, string $theme): array
    {
        $store = $this->releaseStore ?? (function_exists('app') && app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null && $store->isInvalidated($release)) {
            throw new PublicationException('release_invalidated', 409, "Release '{$release}' has been invalidated.", ['release' => $release, 'reason' => $store->invalidationReason($release)]);
        }

        $registry = $this->resolveRelease($release);
        if (! $registry instanceof BlockRegistry) {
            throw new PublicationException('release_not_available', 422, "Release '{$release}' is not registered or unavailable.", ['release' => $release, 'activeRelease' => $this->registry->releaseId]);
        }

        try {
            $registry->verifyIntegrity();
        } catch (\DomainException $e) {
            throw new PublicationException('release_integrity_error', 409, "Release '{$release}' failed integrity verification: {$e->getMessage()}", ['release' => $release], $e);
        }

        foreach ($registry->compatibility as $entry) {
            if (! $entry->compatible) {
                throw new PublicationException('incompatible_release_override', 409, "Release '{$release}' contains incompatible template override '{$entry->overridePath}' ({$entry->status}).", ['release' => $release, 'override' => $entry->overridePath, 'status' => $entry->status]);
            }
        }

        if (! isset($registry->themes[$theme])) {
            throw new PublicationException('theme_not_available', 422, "Theme '{$theme}' is not registered in release '{$registry->releaseId}'.", ['theme' => $theme, 'release' => $release]);
        }

        try {
            $layers = $this->buildLayers->handle(ScopeContext::from($scope)->toExecutionContext(), new ThemeSelection($theme), $registry);
        } catch (\DomainException $e) {
            throw new PublicationException('theme_layer_error', 422, $e->getMessage(), ['theme' => $theme, 'release' => $release], $e);
        }

        return [
            'registry' => $registry,
            'releaseDigest' => CanonicalJson::hash(['assets' => $registry->assets->toArray(), 'checksum' => $registry->checksum, 'releaseId' => $registry->releaseId]),
            'themeDigest' => CanonicalJson::hash(['parent' => $layers->parentTheme, 'parentSpec' => $layers->parentTheme !== null ? ($registry->themes[$layers->parentTheme] ?? null) : null, 'theme' => $theme, 'themeSpec' => $registry->themes[$theme]]),
            'registryChecksum' => $registry->checksum,
        ];
    }

    private function resolveRelease(string $releaseId): ?BlockRegistry
    {
        $store = $this->releaseStore ?? (function_exists('app') && app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null && ($found = $store->find($releaseId, $this->registry)) !== null) {
            return $found;
        }

        return $this->registry->releaseId === $releaseId ? $this->registry : null;
    }

    /**
     * @param  array<string, array<string, int>>  $docMap
     * @return array<string, array<string, Revision>>
     */
    private function loadRevisions(object $scope, array $docMap): array
    {
        $out = [];
        $nodeIds = array_keys($docMap);
        sort($nodeIds, SORT_STRING);
        foreach ($nodeIds as $nodeId) {
            $locales = $docMap[$nodeId];
            ksort($locales, SORT_STRING);
            foreach ($locales as $locale => $revNum) {
                try {
                    $out[$nodeId][$locale] = ContentBridge::readRevision($this->documentRows, $scope, new RevisionKey(ContentBridge::documentKey($scope, $nodeId, $locale), $revNum));
                } catch (ContentException $e) {
                    throw new PublicationException($e->errorCode === 'hidden' ? 'missing_revision' : $e->errorCode, $e->errorCode === 'hidden' ? 404 : $e->httpStatus, "Unable to load revision {$nodeId}/{$locale}#{$revNum}: {$e->getMessage()}", ['nodeId' => $nodeId, 'locale' => $locale, 'revision' => $revNum], $e);
                }
            }
        }

        return $out;
    }

    /** @param array<string, array<string, Revision>> $revisions */
    private function validateMenuUrls(array $revisions, RouteMap $routes): void
    {
        $hosts = array_fill_keys([$routes->canonicalDomain, ...$routes->domainAliases], true);
        $paths = [];
        foreach ($routes->entries as $entry) {
            if ($entry->kind === 'canonical' || $entry->kind === 'redirect') {
                $paths[$entry->normalizedPath] = true;
            }
        }
        foreach ($revisions as $locales) {
            foreach ($locales as $revision) {
                if (! $revision->body instanceof MenuBody) {
                    continue;
                }
                foreach ($revision->body->items as $item) {
                    if ($item->href === null || ! isset($hosts[rtrim(strtolower(parse_url($item->href)['host'] ?? ''), '.')])) {
                        continue;
                    }
                    try {
                        $path = CompileRoutes::normalizeRequestPath(parse_url($item->href)['path'] ?? '/')['normalized'];
                    } catch (PublicationException $e) {
                        throw new PublicationException('dangling_menu_target', 422, previous: $e);
                    }
                    if (! isset($paths[$path])) {
                        throw new PublicationException('dangling_menu_target', 422);
                    }
                }
            }
        }
    }
}
