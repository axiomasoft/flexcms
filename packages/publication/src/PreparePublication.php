<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Data\BeforeAfter;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ThemeSelection;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Sites\Contracts\SiteDirectory;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Prepares a deterministic, verified PublicationCandidate outside any write transaction (C4).
 * Delegates placement-bound media grant verification to PublicationMediaVerifier and
 * external collection snapshot verification to PublicationSnapshotBuilder.
 */
final class PreparePublication
{
    private readonly PublicationMediaVerifier $mediaVerifier;

    private readonly PublicationSnapshotBuilder $snapshotBuilder;

    public function __construct(
        private readonly GenerationRepository $generations,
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

    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        ChangeSet $changeSet,
        string $sessionId = 'default',
        int $ttlSeconds = 600,
    ): PublicationCandidate {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'publish');
        $permVersion = $this->authorizer->snapshotPermissionVersion($scope, $viewer, 'publish');

        $releaseInfo = $this->verifyReleaseAndTheme($scope, $changeSet->release, $changeSet->theme);
        /** @var BlockRegistry $pinnedRegistry */
        $pinnedRegistry = $releaseInfo['registry'];

        $head = $this->generations->head($scope);
        if ($head->generation !== $changeSet->baseGeneration) {
            throw new PublicationException('stale_base_generation', 409, sprintf('Expected base generation %s but active head is %s.', $changeSet->baseGeneration ?? 'null', $head->generation ?? 'null'), ['expectedBase' => $changeSet->baseGeneration, 'actualHead' => $head->generation]);
        }

        $activeManifest = $head->generation !== null ? $this->generations->load($scope, $head) : null;
        $nextGeneration = ($head->generation ?? 0) + 1;

        $beforeNodeMap = $activeManifest instanceof Manifest ? $activeManifest->nodes : [];
        $afterNodeMap = $beforeNodeMap;
        $explicitRevisionsMap = $changeSet->normalizedRevisions();
        foreach ($explicitRevisionsMap as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $afterNodeMap[$nodeId][$locale] = $revNum;
            }
        }
        foreach ($changeSet->withdrawals as $nodeId => $locales) {
            foreach ($locales as $locale => $expected) {
                if (($beforeNodeMap[$nodeId][$locale] ?? null) !== $expected || isset($explicitRevisionsMap[$nodeId][$locale]) || ! in_array($changeSet->purpose, ['publish', 'rollback'], true)) {
                    throw new PublicationException('invalid_withdrawal', 409);
                }
                unset($afterNodeMap[$nodeId][$locale]);
                if ($afterNodeMap[$nodeId] === []) {
                    unset($afterNodeMap[$nodeId]);
                }
            }
        }
        if ($afterNodeMap === [] && $beforeNodeMap === []) {
            throw new PublicationException('empty_candidate', 422, 'Publication candidate has no revisions.');
        }

        $beforeRevs = $this->loadRevisions($scope, $beforeNodeMap);
        $afterRevs = $this->loadRevisions($scope, $afterNodeMap);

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
                    $this->validateDocument->handle($scope, $viewer, $rev->toDraftDocument(0), $sharedValuesByLocale[$locale] ?? [], $effectiveLocked, $effectiveThemeDefaults);
                } catch (ContentException $e) {
                    throw new PublicationException($e->errorCode, $e->httpStatus, "Validation failed for {$nodeId} ({$locale}): {$e->getMessage()}", ['nodeId' => $nodeId, 'locale' => $locale], $e);
                }
            }
        }

        $this->compareImpact->validateGraphIntegrity($afterRevs);

        $manifestGrants = $this->mediaVerifier->verify($scope, $afterRevs, $changeSet->grants, $activeManifest);
        $builtSnapshots = $this->snapshotBuilder->build($scope, $viewer, $changeSet, $afterRevs, $activeManifest, $releaseInfo, $manifestGrants);

        $impact = $this->compareImpact->handle($scope, $viewer, new BeforeAfter(
            baseGeneration: $head->generation,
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
            ?? ($activeManifest instanceof Manifest && $activeManifest->canonicalDomain !== '' ? $activeManifest->canonicalDomain : $this->resolveCanonicalDomain($scope));
        $previousRoutes = ($changeSet->preservePreviousRoutes && $activeManifest instanceof Manifest) ? $activeManifest->routes : [];
        $previousReservedSubtrees = ($changeSet->preservePreviousRoutes && $activeManifest instanceof Manifest) ? $activeManifest->reservedSubtrees : [];
        $mergedAliases = array_values(array_unique(array_map('strtolower', [
            ...($activeManifest instanceof Manifest ? $activeManifest->domainAliases : []),
            ...$this->resolveSiteDomainAliases($scope, $canonicalDomain),
            ...$changeSet->domainAliases,
        ])));
        $supportedLocales = $changeSet->supportedLocales !== []
            ? $changeSet->supportedLocales
            : ($activeManifest instanceof Manifest && $activeManifest->supportedLocales !== [] ? $activeManifest->supportedLocales : ['ru', 'en']);

        $routeMap = $this->compileRoutes->handle($scope, $afterRevs, new RouteContributions(
            generation: $nextGeneration,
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
            siteId: $scope->siteId,
            locale: $scope->locale,
            generation: $nextGeneration,
            baseGeneration: $head->generation,
            release: $changeSet->release,
            theme: $changeSet->theme,
            nodes: $afterNodeMap,
            routes: $routeMap->entries,
            snapshots: $builtSnapshots['snapshots'],
            activeExtensions: $changeSet->activeExtensions !== [] ? $changeSet->activeExtensions : ($activeManifest instanceof Manifest ? $activeManifest->activeExtensions : []),
            grants: $manifestGrants,
            assets: $assets,
            fallbackPackages: $activeManifest instanceof Manifest ? $activeManifest->fallbackPackages : [],
            lockedValues: $effectiveLocked,
            themeDefaults: $effectiveThemeDefaults,
            reservedSubtrees: $routeMap->reservedSubtrees,
            domainAliases: $routeMap->domainAliases,
            canonicalDomain: $routeMap->canonicalDomain,
            supportedLocales: $supportedLocales,
        );

        $candidateId = 'manifest-'.substr(CanonicalJson::hash([$manifest->manifestHash, $impact->impactHash]), 0, 16).'-g'.$nextGeneration;
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-g'.$nextGeneration;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $candidate = new PublicationCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: $scope,
            ownerId: $principal->principalId(),
            permissionVersion: $permVersion,
            release: $changeSet->release,
            theme: $changeSet->theme,
            baseGeneration: $head->generation,
            nextGeneration: $nextGeneration,
            changeSet: $changeSet,
            manifest: $manifest,
            impact: $impact,
            routeMap: $routeMap,
            inputHash: self::computeInputHash($scope, $changeSet->purpose, $head->generation, $explicitRevisionsMap, $impactRef, $candidateId),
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
    public static function computeInputHash(SiteScope $scope, string $purpose, ?int $baseGeneration, array $revisions, string $impactRef, string $manifestRef): string
    {
        return CanonicalJson::hash([
            'baseGeneration' => $baseGeneration,
            'impactRef' => $impactRef,
            'installationId' => $scope->installationId,
            'manifestRef' => $manifestRef,
            'purpose' => $purpose,
            'revisions' => $revisions,
            'siteId' => $scope->siteId,
        ]);
    }

    /** @return array{registry: BlockRegistry, releaseDigest: string, themeDigest: string, registryChecksum: string} */
    public function verifyReleaseAndTheme(SiteScope $scope, string $release, string $theme): array
    {
        $store = $this->releaseStore ?? (app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null && $store->isInvalidated($release)) {
            throw new PublicationException('release_invalidated', 409, "Release '{$release}' has been invalidated and cannot be published or rolled back.", ['release' => $release, 'reason' => $store->invalidationReason($release)]);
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
        $store = $this->releaseStore ?? (app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null && ($found = $store->find($releaseId, $this->registry)) !== null) {
            return $found;
        }

        return $this->registry->releaseId === $releaseId ? $this->registry : null;
    }

    /**
     * @param  array<string, array<string, int>>  $nodeMap
     * @return array<string, array<string, Revision>>
     */
    private function loadRevisions(SiteScope $scope, array $nodeMap): array
    {
        $out = [];
        $nodeIds = array_keys($nodeMap);
        sort($nodeIds, SORT_STRING);
        foreach ($nodeIds as $nodeId) {
            $locales = $nodeMap[$nodeId];
            ksort($locales, SORT_STRING);
            foreach ($locales as $locale => $revNum) {
                try {
                    $out[$nodeId][$locale] = $this->documentRows->read($scope, new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $revNum));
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

    private function resolveCanonicalDomain(SiteScope $scope): string
    {
        return app(SiteDirectory::class)->canonicalDomain($scope) ?? 'site.test';
    }

    /** @return list<string> */
    private function resolveSiteDomainAliases(SiteScope $scope, string $canonicalDomain): array
    {
        $canonicalLower = strtolower($canonicalDomain);
        $aliases = [];
        foreach (app(SiteDirectory::class)->domainHosts($scope) as $h) {
            if (strtolower($h) !== $canonicalLower) {
                $aliases[] = strtolower($h);
            }
        }

        return array_values(array_unique($aliases));
    }
}
