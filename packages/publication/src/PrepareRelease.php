<?php

declare(strict_types=1);

namespace Flex\Publication;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\EffectiveValues;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Publication\PreparePagePlacements;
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
use Flex\Publication\Internal\DocumentNames;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\PublicationMediaVerifier;
use Flex\Publication\Internal\PublicationSnapshotBuilder;
use Flex\Publication\Internal\ReleaseDefaults;
use Flex\Publication\Internal\ReleaseRevisions;
use Flex\Publication\Internal\ReleaseStore;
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
        private readonly PublicationAuthorizer $authorizer,
        private readonly ReleaseDefaults $defaults,
        private readonly ReservedSubtreeRegistry $reservedSubtrees,
        private readonly CollectReferences $collectReferences = new CollectReferences,
        private readonly BuildLayers $buildLayers = new BuildLayers,
        private readonly ?SnapshotVerifier $snapshotVerifier = null,
        private readonly ?ReleaseStore $releaseStore = null,
        private readonly ?BlockSnapshotRegistry $snapshotRegistry = null,
        ?PlacementVisibilityService $mediaVisibility = null,
        ?PreparePagePlacements $pagePlacements = null,
    ) {
        $this->mediaVerifier = new PublicationMediaVerifier($this->authorizer, new EffectiveValuesResolver($snapshotRegistry), $mediaVisibility, $pagePlacements);
        $this->snapshotBuilder = new PublicationSnapshotBuilder($this->collectReferences, $this->snapshotVerifier, $this->snapshotRegistry);
    }

    public function handle(
        ExecutionContext $scope,
        Principal $viewer,
        ChangeSet $changeSet,
        string $sessionId = 'default',
        int $ttlSeconds = 600,
        bool $prepareImages = false,
    ): ReleaseCandidate {
        $auth = $this->authorizer->lockAndVerify($scope, $viewer, 'publish');
        $principal = $auth['principal'];
        $permVersion = $auth['permissionVersion'];

        $head = $this->releases->head($scope);
        if ($head->releaseNo !== $changeSet->baseReleaseNo) {
            throw new PublicationException('stale_base_release_no', 409, sprintf('Expected base release %s but active head is %s.', $changeSet->baseReleaseNo ?? 'null', $head->releaseNo ?? 'null'), ['expectedBase' => $changeSet->baseReleaseNo, 'actualHead' => $head->releaseNo]);
        }

        $activeManifest = $head->releaseNo !== null ? $this->releases->load($scope, $head) : null;
        $nextReleaseNo = ($head->releaseNo ?? 0) + 1;

        $release = $changeSet->release ?? $this->defaults->release($activeManifest);
        $theme = $changeSet->theme ?? $this->defaults->theme($activeManifest);
        $releaseInfo = $this->verifyReleaseAndTheme($scope, $release, $theme);
        /** @var BlockRegistry $pinnedRegistry */
        $pinnedRegistry = $releaseInfo['registry'];

        $beforeDocMap = $activeManifest instanceof Manifest ? $activeManifest->documents : [];
        $afterDocMap = $beforeDocMap;
        $changeSet = $this->nameDocuments($scope, $changeSet, $beforeDocMap);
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

        try {
            $revisions = ReleaseRevisions::load($this->documentRows, $scope, $beforeDocMap, $afterDocMap);
        } catch (ContentException $e) {
            throw new PublicationException($e->errorCode === 'hidden' ? 'missing_revision' : $e->errorCode, $e->errorCode === 'hidden' ? 404 : $e->httpStatus, "Unable to load the release documents: {$e->getMessage()}", previous: $e);
        }
        $beforeRevs = $revisions->before;
        $afterRevs = $revisions->after;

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
            $this->authorizer->assertDocumentsAllowed($scope, $viewer, $explicitRevisionObjects, 'publish', checkPublicationRight: false);
        }

        $revisionHashes = [];
        $shared = [];
        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                $revisionHashes[$nodeId][$locale] = $rev->documentHash;
                // Route contributions can target arbitrary IDs. Only the pinned revision proves its kind.
                if ($rev->kind !== NodeKind::Page) {
                    $shared[$nodeId] = true;
                }
            }
        }

        $effectiveThemeDefaults = $changeSet->purpose !== 'rollback'
            && $changeSet->themeDefaultsByBlock === []
            && $activeManifest instanceof Manifest
            && $activeManifest->theme === $theme
            && $activeManifest->release === $release
                ? $activeManifest->themeDefaults
                : EffectiveValuesResolver::resolveThemeDefaults($pinnedRegistry, $theme, $changeSet->themeDefaultsByBlock);
        $effectiveLocked = $changeSet->purpose === 'rollback' || $changeSet->lockedValuesByInstance !== []
            ? EffectiveValuesResolver::normalizeNestedMap($changeSet->lockedValuesByInstance)
            : ($activeManifest instanceof Manifest ? $activeManifest->lockedValues : []);

        $aliases = DocumentNames::referenceAliases($this->documentRows, $scope, $afterRevs);
        $sharedValuesByLocale = [];
        foreach (EffectiveValuesResolver::resolveSectionsFromRevisions($afterRevs, $aliases) as $locale => $secMap) {
            foreach ($secMap as $secId => $entry) {
                $sharedValuesByLocale[$locale][$secId] = $entry['values'];
            }
        }

        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                try {
                    $this->validateDocument->handle($scope, $viewer, $rev->toDraftDocument(0), new EffectiveValues(
                        locked: $effectiveLocked,
                        sharedSections: $sharedValuesByLocale[$locale] ?? [],
                        themeDefaults: $effectiveThemeDefaults,
                    ));
                } catch (ContentException $e) {
                    throw new PublicationException($e->errorCode, $e->httpStatus, "Validation failed for {$nodeId} ({$locale}): {$e->getMessage()}", ['nodeId' => $nodeId, 'locale' => $locale], $e);
                }
            }
        }

        $this->compareImpact->validateGraphIntegrity($afterRevs, $aliases);

        $manifestPlacements = $this->mediaVerifier->verify(
            $scope, $viewer, $changeSet->grants, $changeSet->purpose === 'rollback' ? null : $activeManifest, $prepareImages,
            $this->mediaVerifier->images($afterRevs, $pinnedRegistry, $sharedValuesByLocale, $effectiveLocked, $effectiveThemeDefaults),
        );
        $builtSnapshots = $this->snapshotBuilder->build($scope, $viewer, $changeSet, $afterRevs, $activeManifest, ['release' => $release.':'.$releaseInfo['releaseDigest'], 'theme' => $theme.':'.$releaseInfo['themeDigest']], $manifestPlacements);

        $impact = $this->compareImpact->handle($scope, $viewer, new BeforeAfter(
            baseGeneration: $head->releaseNo,
            beforeRevisions: $beforeRevs,
            afterRevisions: $afterRevs,
            lockedValuesByInstance: $effectiveLocked,
            themeDefaultsByBlock: $effectiveThemeDefaults,
            sourceVersions: $builtSnapshots['sourceVersions'],
            verifyIndex: true,
            beforeLockedValuesByInstance: $activeManifest instanceof Manifest ? $activeManifest->lockedValues : [],
            beforeThemeDefaultsByBlock: $activeManifest instanceof Manifest ? $activeManifest->themeDefaults : [],
        ));

        // Media preparation and external snapshot confirmation can wait, so re-verify affected pages in full.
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

        $rawCanonical = $changeSet->canonicalDomain ?? $this->defaults->canonicalDomain($scope, $activeManifest);
        $canonicalDomain = ReleaseDefaults::normalizeDomain($rawCanonical);
        $previousRoutes = ($changeSet->preservePreviousRoutes && $activeManifest instanceof Manifest) ? $activeManifest->routes : [];
        $previousReservedSubtrees = ($changeSet->preservePreviousRoutes && $activeManifest instanceof Manifest) ? $activeManifest->reservedSubtrees : [];
        $previousCanonical = $activeManifest instanceof Manifest && $activeManifest->canonicalDomain !== ''
            ? ReleaseDefaults::normalizeDomain($activeManifest->canonicalDomain)
            : null;
        $mergedAliases = array_values(array_unique(array_filter(
            array_map(static fn (string $alias): string => rtrim(strtolower(trim($alias)), './'), [
                ...($activeManifest instanceof Manifest ? $activeManifest->domainAliases : []),
                ...($previousCanonical !== null && $previousCanonical !== $canonicalDomain ? [$previousCanonical] : []),
                ...$changeSet->domainAliases,
            ]),
            static fn (string $alias): bool => $alias !== '' && $alias !== $canonicalDomain,
        )));
        $supportedLocales = $changeSet->supportedLocales !== []
            ? ReleaseDefaults::normalizeLocales($changeSet->supportedLocales)
            : $this->defaults->locales($scope, $activeManifest);
        $effectiveLocale = $changeSet->defaultLocale !== null
            ? ReleaseDefaults::normalizeLocale($changeSet->defaultLocale)
            : $this->defaults->defaultLocale($scope, $activeManifest);
        if (! in_array($effectiveLocale, $supportedLocales, true)) {
            throw new PublicationException(
                'default_locale_not_enabled',
                422,
                "Default locale '{$effectiveLocale}' must be included in enabled locales.",
                ['defaultLocale' => $effectiveLocale, 'supportedLocales' => $supportedLocales],
            );
        }
        if ($changeSet->purpose === 'publish') {
            $this->defaults->assertSiteSettingsForPublish($scope, $canonicalDomain, $supportedLocales);
        } elseif ($changeSet->purpose === 'rollback') {
            $this->defaults->assertRollbackDomainActive($scope, $canonicalDomain);
        }
        $this->assertPublishedPageLocalesEnabled($afterRevs, $supportedLocales);

        $compileScope = $effectiveLocale === $scope->locale
            ? $scope
            : ExecutionContext::fromScalarProjection(['locale' => $effectiveLocale] + $scope->toScalarProjection());

        $routeMap = $this->compileRoutes->handle($compileScope, $afterRevs, new RouteContributions(
            canonicalDomain: $canonicalDomain,
            entries: $changeSet->routeContributions,
            reservedPrefixes: $changeSet->reservedPrefixes,
            reservedSubtrees: $this->reservedSubtrees->all(),
            goneEntries: $changeSet->goneEntries,
            previousRoutes: $previousRoutes,
            domainAliases: $mergedAliases,
            catalogAdapter: $changeSet->catalogAdapter,
            supportedLocales: $supportedLocales,
            replacedRouteOwners: $changeSet->replacedRouteOwners,
            previousReservedSubtrees: $previousReservedSubtrees,
            releaseReservedSubtrees: $changeSet->releaseReservedSubtrees,
            releaseNo: $nextReleaseNo,
            documentAliases: $aliases,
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
            installationId: $scope->installationId,
            siteId: $scope->scope->scopeId,
            locale: $effectiveLocale,
            releaseNo: $nextReleaseNo,
            baseReleaseNo: $head->releaseNo,
            release: $release,
            theme: $theme,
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
            sharedDocumentIds: array_map(strval(...), array_keys($shared)),
        );

        $candidateId = ReleaseCandidate::manifestRef($manifest, $impact, $changeSet->purpose);
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-r'.$nextReleaseNo;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $candidate = new ReleaseCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: $scope,
            ownerId: $principal->principalId(),
            permissionVersion: $permVersion,
            release: $release,
            theme: $theme,
            baseReleaseNo: $head->releaseNo,
            nextReleaseNo: $nextReleaseNo,
            changeSet: $changeSet,
            manifest: $manifest,
            impact: $impact,
            routeMap: $routeMap,
            inputHash: self::computeInputHash($scope, $changeSet->purpose, $head->releaseNo, $explicitRevisionsMap, $impactRef, $candidateId),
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

    /**
     * A document has a UUID and a handle. The release keeps the name of the active release, otherwise the handle,
     * so one document never appears twice.
     *
     * @param  array<string, array<string, int>>  $active
     */
    private function nameDocuments(ExecutionContext $scope, ChangeSet $changeSet, array $active): ChangeSet
    {
        $requested = array_map(strval(...), array_keys($changeSet->revisions + $changeSet->withdrawals));
        $names = DocumentNames::map($this->documentRows, $scope, $active, $requested);

        return $changeSet->renameDocuments($names);
    }

    /** @param array<string, array<string, int>> $revisions */
    public static function computeInputHash(ExecutionContext $scope, string $purpose, ?int $baseReleaseNo, array $revisions, string $impactRef, string $manifestRef): string
    {
        return CanonicalJson::hash([
            'baseReleaseNo' => $baseReleaseNo,
            'impactRef' => $impactRef,
            'installationId' => $scope->installationId,
            'manifestRef' => $manifestRef,
            'purpose' => $purpose,
            'revisions' => $revisions,
            'siteId' => $scope->scope->scopeId,
        ]);
    }

    /** @return array{registry: BlockRegistry, releaseDigest: string, themeDigest: string, registryChecksum: string} */
    public function verifyReleaseAndTheme(ExecutionContext $scope, string $release, string $theme): array
    {
        $store = $this->releaseStore;
        if ($store instanceof ReleaseStore && $store->isInvalidated($release)) {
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
            $layers = $this->buildLayers->handle($scope, new ThemeSelection($theme), $registry);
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
        $store = $this->releaseStore;
        if ($store instanceof ReleaseStore && ($found = $store->find($releaseId, $this->registry)) instanceof BlockRegistry) {
            return $found;
        }

        return $this->registry->releaseId === $releaseId ? $this->registry : null;
    }

    /**
     * @param  array<string, array<string, Revision>>  $afterRevs
     * @param  list<string>  $supportedLocales
     */
    private function assertPublishedPageLocalesEnabled(array $afterRevs, array $supportedLocales): void
    {
        $enabled = array_fill_keys($supportedLocales, true);
        $pages = [];
        $missingLocales = [];

        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if ($rev->kind !== NodeKind::Page || isset($enabled[$locale])) {
                    continue;
                }
                $missingLocales[$locale] = true;
                $pages[] = [
                    'nodeId' => $nodeId,
                    'locale' => $locale,
                    'slug' => $rev->body instanceof PageBody ? $rev->body->slug : '',
                ];
            }
        }

        if ($pages !== []) {
            $localeList = array_keys($missingLocales);
            sort($localeList, SORT_STRING);
            throw new PublicationException(
                'locale_has_published_pages',
                422,
                sprintf('Cannot remove locales (%s) while published pages exist for them.', implode(', ', $localeList)),
                ['locales' => $localeList, 'pages' => $pages],
            );
        }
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
