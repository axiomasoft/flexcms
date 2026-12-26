<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\MediaPublication\PreparedGrant;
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
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\Internal\SnapshotNormalizer;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ThemeSelection;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Prepares a deterministic, verified PublicationCandidate outside any write transaction (C4).
 * Reads ONE snapshot of active head, replaces ONLY revisions explicitly named in ChangeSet,
 * enforces per-document authorization (T11-R1-03), release/theme integrity (T11-R1-08),
 * placement-bound media grants with mandatory RestrictionJournal (T11-R1-01/02),
 * full snapshot content verification (T11-R1-07), unified effective values (T11-R1-09),
 * N09 reference parity, and route/catalog verification (T11-R1-10/11/12).
 */
final class PreparePublication
{
    public function __construct(
        private readonly GenerationRows $generations,
        private readonly DocumentRows $documentRows,
        private readonly CompareImpact $compareImpact,
        private readonly CompileRoutes $compileRoutes,
        private readonly ValidateDocument $validateDocument,
        private readonly BlockRegistry $registry,
        private readonly CandidateStore $candidates,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
        private readonly CollectReferences $collectReferences = new CollectReferences(),
        private readonly BuildLayers $buildLayers = new BuildLayers(),
        private readonly ?SnapshotVerifier $snapshotVerifier = null,
        private readonly ?ReleaseStore $releaseStore = null,
    ) {}

    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        ChangeSet $changeSet,
        string $sessionId = 'default',
        int $ttlSeconds = 600,
    ): PublicationCandidate {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'publish');
        $permVersion = $this->authorizer->snapshotPermissionVersion($scope, $viewer, 'publish');

        // 1. Verify pinned release & theme compatibility BEFORE loading candidate data (T11-R1-08).
        $releaseInfo = $this->verifyReleaseAndTheme($scope, $changeSet->release, $changeSet->theme);
        /** @var BlockRegistry $pinnedRegistry */
        $pinnedRegistry = $releaseInfo['registry'];

        // 2. Take ONE snapshot of active head & manifest.
        $head = $this->generations->head($scope);
        if ($head->generation !== $changeSet->baseGeneration) {
            throw new PublicationException(
                'stale_base_generation',
                409,
                sprintf(
                    'Expected base generation %s but active head is %s.',
                    $changeSet->baseGeneration ?? 'null',
                    $head->generation ?? 'null',
                ),
                ['expectedBase' => $changeSet->baseGeneration, 'actualHead' => $head->generation],
            );
        }

        $activeManifest = $head->generation !== null ? $this->generations->load($scope, $head) : null;
        $nextGeneration = ($head->generation ?? 0) + 1;

        // 3. Build candidate revision map: start from active manifest ONLY, replace ONLY explicit ChangeSet entries.
        $beforeNodeMap = $activeManifest !== null ? $activeManifest->nodes : [];
        $afterNodeMap = $beforeNodeMap;
        $explicitRevisionsMap = $changeSet->normalizedRevisions();
        foreach ($explicitRevisionsMap as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $afterNodeMap[$nodeId][$locale] = $revNum;
            }
        }
        // Explicit removals participate in the same graph, route and grant checks as replacements.
        foreach ($changeSet->withdrawals as $nodeId => $locales) {
            foreach ($locales as $locale => $expected) {
                if (!is_int($expected) || ($beforeNodeMap[$nodeId][$locale] ?? null) !== $expected
                    || isset($explicitRevisionsMap[$nodeId][$locale])
                    || !in_array($changeSet->purpose, ['publish', 'rollback'], true)) {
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

        // 4. Load immutable revisions for before & after (verifying document_hash on every revision).
        $beforeRevs = $this->loadRevisions($scope, $beforeNodeMap);
        $afterRevs = $this->loadRevisions($scope, $afterNodeMap);

        // 4b. Per-document authorization on every explicitly targeted document BEFORE impact/routes (T11-R1-03).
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

        // 5. Compute unified theme defaults & locked pins (T11-R1-09) and validate every document.
        $effectiveThemeDefaults = EffectiveValuesResolver::resolveThemeDefaults(
            $pinnedRegistry,
            $changeSet->theme,
            $changeSet->themeDefaultsByBlock,
        );
        $effectiveLocked = $changeSet->lockedValuesByInstance !== []
            ? EffectiveValuesResolver::normalizeNestedMap($changeSet->lockedValuesByInstance)
            : ($activeManifest !== null ? $activeManifest->lockedValues : []);

        $resolvedSectionsByLocale = EffectiveValuesResolver::resolveSectionsFromRevisions($afterRevs);
        $sharedValuesByLocale = [];
        foreach ($resolvedSectionsByLocale as $locale => $secMap) {
            foreach ($secMap as $secId => $entry) {
                $sharedValuesByLocale[$locale][$secId] = $entry['values'];
            }
        }

        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                try {
                    $this->validateDocument->handle(
                        $scope,
                        $viewer,
                        $rev->toDraftDocument(0),
                        $sharedValuesByLocale[$locale] ?? [],
                        $effectiveLocked,
                        $effectiveThemeDefaults,
                    );
                } catch (ContentException $e) {
                    throw new PublicationException(
                        $e->errorCode,
                        $e->httpStatus,
                        "Validation failed for {$nodeId} ({$locale}): {$e->getMessage()}",
                        ['nodeId' => $nodeId, 'locale' => $locale],
                        $e,
                    );
                }
            }
        }

        // 5b. Fail fast on graph integrity errors (dangling links, cycles, duplicate instances) before external I/O.
        $this->compareImpact->validateGraphIntegrity($afterRevs);

        // 6. Verify all referenced media usages have placement-bound, unrevoked, C10-permitted grants (T11-R1-01/02).
        $manifestGrants = $this->resolveAndVerifyMediaGrants($scope, $afterRevs, $changeSet->grants, $activeManifest);

        // 7. Merge & verify external collection snapshots (T11-R1-07: mandatory presence + full content digest + owner confirm).
        $requiredCollections = $this->collectRequiredCollections($scope, $afterRevs);
        $mergedSnapshots = $activeManifest !== null ? $activeManifest->snapshots : [];
        foreach ($changeSet->snapshots as $collectionName => $snapshotData) {
            if (!is_array($snapshotData)) {
                throw new PublicationException('invalid_snapshot_shape', 422, "Snapshot '{$collectionName}' must be an object.");
            }
            $mergedSnapshots[(string) $collectionName] = $snapshotData;
        }
        if ($changeSet->purpose === 'rollback') {
            // A partial rollback may still need active snapshots. Only the resulting pages determine which ones.
            $mergedSnapshots = array_intersect_key($mergedSnapshots, array_fill_keys($requiredCollections, true));
        }
        ksort($mergedSnapshots, SORT_STRING);

        foreach ($requiredCollections as $reqCol) {
            if (!array_key_exists($reqCol, $mergedSnapshots)) {
                throw new PublicationException(
                    'missing_snapshot',
                    422,
                    "Required external collection snapshot '{$reqCol}' is missing from candidate.",
                    ['collection' => $reqCol],
                );
            }
        }

        if ($mergedSnapshots !== [] && $this->snapshotVerifier === null) {
            throw new PublicationException(
                'snapshot_verifier_unavailable',
                503,
                'SnapshotVerifier is required to confirm external collection snapshots.',
            );
        }

        $verifiedSnapshots = [];
        $sourceVersions = [
            'release' => $changeSet->release.':'.$releaseInfo['releaseDigest'],
            'theme' => $changeSet->theme.':'.$releaseInfo['themeDigest'],
        ];
        foreach ($mergedSnapshots as $colName => $snap) {
            $normSnap = SnapshotNormalizer::verifyAndNormalize($scope, $snap, (string) $colName);
            $sourceVersions['snapshot:'.$colName] = $normSnap['sourceDigest'];

            if ($this->snapshotVerifier !== null) {
                $check = $this->snapshotVerifier->confirm($scope, $viewer, (string) $colName, $normSnap['canonical']);
                if ($check['status'] !== 'unchanged') {
                    throw new PublicationException(
                        $check['status'] === 'denied' ? 'forbidden' : 'source_changed',
                        $check['status'] === 'denied' ? 403 : 409,
                        "External snapshot '{$colName}' check failed: {$check['status']}.",
                        ['collection' => $colName, 'check' => $check],
                    );
                }
            }
            $verifiedSnapshots[(string) $colName] = $normSnap['canonical'];
        }
        foreach ($manifestGrants as $g) {
            $sourceVersions['grant:'.$g['grantId'].':'.$g['locationHash']] = $g['version'].':'.$g['sha256'];
        }

        // 8. Run CompareImpact (full N09 cms_references vs tree parity + linked/changed + exceptions).
        $impact = $this->compareImpact->handle(
            $scope,
            $viewer,
            new BeforeAfter(
                baseGeneration: $head->generation,
                beforeRevisions: $beforeRevs,
                afterRevisions: $afterRevs,
                lockedValuesByInstance: $effectiveLocked,
                themeDefaultsByBlock: $effectiveThemeDefaults,
                sourceVersions: $sourceVersions,
                verifyIndex: true,
            ),
        );

        // 8b. Re-check per-document authorization for ALL pages affected by this change (e.g. via shared section) (T11-R1-03).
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

        // 9. Compile & validate routes (system prefixes, catalog subtrees, NFC, redirects, cycles, sitemap, locales) (T11-R1-10/11/12).
        $canonicalDomain = $changeSet->canonicalDomain
            ?? ($activeManifest !== null && $activeManifest->canonicalDomain !== '' ? $activeManifest->canonicalDomain : $this->resolveCanonicalDomain($scope));
        $previousRoutes = ($changeSet->preservePreviousRoutes && $activeManifest !== null) ? $activeManifest->routes : [];
        $previousReservedSubtrees = ($changeSet->preservePreviousRoutes && $activeManifest !== null) ? $activeManifest->reservedSubtrees : [];
        $mergedAliases = array_values(array_unique(array_map(
            'strtolower',
            [
                ...($activeManifest !== null ? $activeManifest->domainAliases : []),
                ...$this->resolveSiteDomainAliases($scope, $canonicalDomain),
                ...$changeSet->domainAliases,
            ],
        )));
        $supportedLocales = $changeSet->supportedLocales !== []
            ? $changeSet->supportedLocales
            : ($activeManifest !== null && $activeManifest->supportedLocales !== [] ? $activeManifest->supportedLocales : ['ru', 'en']);

        $routeMap = $this->compileRoutes->handle(
            $scope,
            $afterRevs,
            new RouteContributions(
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
            ),
        );
        $this->validateMenuUrls($afterRevs, $routeMap);

        // Capture verified catalog entity metadata for re-verification inside Publish before CAS (T11-R1-10).
        $catalogVerifications = [];
        if ($changeSet->catalogAdapter !== null) {
            foreach ($changeSet->routeContributions as $contrib) {
                if ($contrib->owner === 'store.catalog' && $contrib->entityId !== null && $contrib->entityType !== null) {
                    $adapterCanonical = $changeSet->catalogAdapter->findCanonical($scope, $contrib->entityType, $contrib->entityId, $contrib->locale);
                    if ($adapterCanonical !== null) {
                        $k = "{$contrib->locale}|{$contrib->entityType}|{$contrib->entityId}";
                        $catalogVerifications[$k] = [
                            'entityType' => $contrib->entityType,
                            'entityId' => $contrib->entityId,
                            'locale' => $contrib->locale,
                            'canonicalSlug' => (string) $adapterCanonical['slug'],
                        ];
                    }
                }
            }
        }

        // 10. Assemble immutable Manifest with pinned release/theme digests, effective inputs, and route metadata.
        $assets = $changeSet->assets !== [] ? $changeSet->assets : [
            'releaseId' => $pinnedRegistry->releaseId,
            'registryRelease' => $pinnedRegistry->releaseId,
            'registryChecksum' => $pinnedRegistry->checksum,
            'releaseDigest' => $releaseInfo['releaseDigest'],
            'themeDigest' => $releaseInfo['themeDigest'],
            'manifest' => $pinnedRegistry->assets->toArray(),
        ];

        $activeExtensions = $changeSet->activeExtensions !== []
            ? $changeSet->activeExtensions
            : ($activeManifest !== null ? $activeManifest->activeExtensions : []);

        $fallbackPackages = $activeManifest !== null ? $activeManifest->fallbackPackages : [];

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
            snapshots: $verifiedSnapshots,
            activeExtensions: $activeExtensions,
            grants: $manifestGrants,
            assets: $assets,
            fallbackPackages: $fallbackPackages,
            lockedValues: $effectiveLocked,
            themeDefaults: $effectiveThemeDefaults,
            reservedSubtrees: $routeMap->reservedSubtrees,
            domainAliases: $routeMap->domainAliases,
            canonicalDomain: $routeMap->canonicalDomain,
            supportedLocales: $supportedLocales,
        );

        $candidateId = 'manifest-'.substr(CanonicalJson::hash([$manifest->manifestHash, $impact->impactHash]), 0, 16).'-g'.$nextGeneration;
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-g'.$nextGeneration;

        // Input hash matches 04-publication.md: installation, site, purpose, baseGeneration, explicit revisions, refs.
        $inputHash = self::computeInputHash(
            scope: $scope,
            purpose: $changeSet->purpose,
            baseGeneration: $head->generation,
            revisions: $explicitRevisionsMap,
            impactRef: $impactRef,
            manifestRef: $candidateId,
        );

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $expiresAt = $now->modify("+{$ttlSeconds} seconds");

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
            inputHash: $inputHash,
            preparedAt: $now,
            expiresAt: $expiresAt,
            sessionId: $sessionId,
            revisionHashes: $revisionHashes,
            fallbackPackage: null,
            catalogVerifications: $catalogVerifications,
        );

        $this->candidates->put($candidate);

        return $candidate;
    }

    /**
     * @param array<string, array<string, int>> $revisions
     */
    public static function computeInputHash(
        SiteScope $scope,
        string $purpose,
        ?int $baseGeneration,
        array $revisions,
        string $impactRef,
        string $manifestRef,
    ): string {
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

    /**
     * Verifies that the exact requested release exists, passes full cryptographic bundle integrity,
     * has no incompatible template overrides, and supports the requested theme for this site (T11-R1-08).
     *
     * @return array{registry: BlockRegistry, releaseDigest: string, themeDigest: string, registryChecksum: string}
     */
    public function verifyReleaseAndTheme(SiteScope $scope, string $release, string $theme): array
    {
        $store = $this->releaseStore ?? (app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null && $store->isInvalidated($release)) {
            throw new PublicationException(
                'release_invalidated',
                409,
                "Release '{$release}' has been invalidated and cannot be published or rolled back.",
                ['release' => $release, 'reason' => $store->invalidationReason($release)],
            );
        }

        $registry = $this->resolveRelease($release);
        if ($registry === null) {
            throw new PublicationException(
                'release_not_available',
                422,
                "Release '{$release}' is not registered or unavailable.",
                ['release' => $release, 'activeRelease' => $this->registry->releaseId],
            );
        }

        try {
            $registry->verifyIntegrity();
        } catch (\DomainException $e) {
            throw new PublicationException(
                'release_integrity_error',
                409,
                "Release '{$release}' failed integrity verification: {$e->getMessage()}",
                ['release' => $release],
                $e,
            );
        }

        foreach ($registry->compatibility as $entry) {
            if (!$entry->compatible) {
                throw new PublicationException(
                    'incompatible_release_override',
                    409,
                    "Release '{$release}' contains incompatible template override '{$entry->overridePath}' ({$entry->status}).",
                    ['release' => $release, 'override' => $entry->overridePath, 'status' => $entry->status],
                );
            }
        }

        if (!isset($registry->themes[$theme])) {
            throw new PublicationException(
                'theme_not_available',
                422,
                "Theme '{$theme}' is not registered in release '{$registry->releaseId}'.",
                ['theme' => $theme, 'release' => $release],
            );
        }

        try {
            $layers = $this->buildLayers->handle($scope, new ThemeSelection($theme), $registry);
        } catch (\DomainException $e) {
            throw new PublicationException(
                'theme_layer_error',
                422,
                $e->getMessage(),
                ['theme' => $theme, 'release' => $release],
                $e,
            );
        }

        $releaseDigest = CanonicalJson::hash([
            'assets' => $registry->assets->toArray(),
            'checksum' => $registry->checksum,
            'releaseId' => $registry->releaseId,
        ]);
        $themeDigest = CanonicalJson::hash([
            'parent' => $layers->parentTheme,
            'parentSpec' => $layers->parentTheme !== null ? ($registry->themes[$layers->parentTheme] ?? null) : null,
            'theme' => $theme,
            'themeSpec' => $registry->themes[$theme],
        ]);

        return [
            'registry' => $registry,
            'releaseDigest' => $releaseDigest,
            'themeDigest' => $themeDigest,
            'registryChecksum' => $registry->checksum,
        ];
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

    /**
     * @param array<string, array<string, int>> $nodeMap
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
                    $out[$nodeId][$locale] = $this->documentRows->read(
                        $scope,
                        new RevisionKey(new DocumentKey($scope, $nodeId, (string) $locale), (int) $revNum),
                    );
                } catch (ContentException $e) {
                    throw new PublicationException(
                        $e->errorCode === 'hidden' ? 'missing_revision' : $e->errorCode,
                        $e->errorCode === 'hidden' ? 404 : $e->httpStatus,
                        "Unable to load revision {$nodeId}/{$locale}#{$revNum}: {$e->getMessage()}",
                        ['nodeId' => $nodeId, 'locale' => $locale, 'revision' => $revNum],
                        $e,
                    );
                }
            }
        }

        return $out;
    }

    /**
     * Verifies every image usage in candidate pages has a placement-bound, unrevoked, C10-permitted grant (T11-R1-01/02).
     * Rejects mismatched consumer/location_hash, extra unused grants, duplicate grants, and missing RestrictionJournal!
     *
     * @param array<string, array<string, Revision>> $afterRevs
     * @param list<PreparedGrant> $selectedGrants
     * @return list<array<string, mixed>>
     */
    private function resolveAndVerifyMediaGrants(
        SiteScope $scope,
        array $afterRevs,
        array $selectedGrants,
        ?Manifest $activeManifest,
    ): array {
        // 1. Collect EVERY image usage across all candidate pages with exact (locale, nodeId, consumer, instance, slot, locationHash, fileRef).
        /** @var array<string, array{nodeId: string, locale: string, consumer: ?string, instance: string, slot: string, locationHash: string, fileRef: string}> $usagesByConsumerLoc */
        $usagesByConsumerLoc = [];
        /** @var array<string, array{nodeId: string, locale: string, consumer: ?string, instance: string, slot: string, locationHash: string, fileRef: string}> $usagesByNodeLoc */
        $usagesByNodeLoc = [];

        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if (!$rev->body instanceof PageBody) {
                    continue;
                }
                $consumer = $this->resolvePageConsumerId($scope, (string) $nodeId, $rev->body->slug);
                $pageUsages = [];
                $this->collectImageUsagesFromSlots($rev->body->slots, $pageUsages);
                foreach ($pageUsages as $u) {
                    $locHash = hash('sha256', json_encode([$u['instance'], $u['slot']], JSON_THROW_ON_ERROR));
                    $entry = [
                        'nodeId' => (string) $nodeId,
                        'locale' => (string) $locale,
                        'consumer' => $consumer,
                        'instance' => $u['instance'],
                        'slot' => $u['slot'],
                        'locationHash' => $locHash,
                        'fileRef' => $u['fileRef'],
                    ];
                    $nodeKey = "{$locale}|{$nodeId}|{$locHash}";
                    $usagesByNodeLoc[$nodeKey] = $entry;
                    if ($consumer !== null) {
                        $consumerKey = "{$locale}|{$consumer}|{$locHash}";
                        $usagesByConsumerLoc[$consumerKey] = $entry;
                    }
                }
            }
        }

        $hasAnyMedia = $usagesByNodeLoc !== [] || $selectedGrants !== [];
        if (!$hasAnyMedia) {
            return [];
        }

        // T11-R1-02: RestrictionJournal is MANDATORY whenever media is present (zero fail-open fallback!).
        if (!app()->bound(RestrictionJournal::class)) {
            throw new PublicationException(
                'journal_unavailable',
                503,
                'RestrictionJournal is required to verify media publication grants.',
            );
        }
        $grantsRepo = new Grants(app(RestrictionJournal::class));

        /** @var array<string, array<string, mixed>> $matchedByNodeLoc */
        $matchedByNodeLoc = [];

        // 2. Verify every explicitly selected PreparedGrant against T10 (consumer + location_hash + fileRef + C10).
        foreach ($selectedGrants as $prepared) {
            try {
                [$source, $row] = $grantsRepo->pair($scope, $prepared->ref, null);
                $grantsRepo->allowed($scope, $source, $row);
            } catch (Denied $e) {
                throw new PublicationException(
                    $e->getMessage(),
                    $e->getCode() ?: 409,
                    "Media grant '{$prepared->ref->id}' rejected: {$e->getMessage()}.",
                    ['grantId' => $prepared->ref->id],
                    $e,
                );
            }
            if ($prepared != PreparedGrant::fromRow($row) || !hash_equals((string) $row->sha256, $prepared->sha256)) {
                throw new PublicationException(
                    'grant_changed',
                    409,
                    "Media grant '{$prepared->ref->id}' changed since preparation.",
                    ['grantId' => $prepared->ref->id],
                );
            }

            $rowLocale = (string) $row->locale;
            $rowConsumer = (string) $row->consumer;
            $rowLocHash = (string) $row->location_hash;
            $rowFileRef = (string) $row->file_ref;
            $consumerKey = "{$rowLocale}|{$rowConsumer}|{$rowLocHash}";

            $usage = $usagesByConsumerLoc[$consumerKey] ?? null;
            if ($usage === null) {
                throw new PublicationException(
                    'grant_use_mismatch',
                    409,
                    "Media grant '{$prepared->ref->id}' does not match any candidate placement (consumer/location mismatch or unused grant).",
                    [
                        'grantId' => $prepared->ref->id,
                        'consumer' => $rowConsumer,
                        'locationHash' => $rowLocHash,
                        'locale' => $rowLocale,
                    ],
                );
            }
            if ($usage['fileRef'] !== $rowFileRef) {
                throw new PublicationException(
                    'grant_file_mismatch',
                    409,
                    "Media grant '{$prepared->ref->id}' fileRef does not match placement '{$usage['nodeId']}/{$usage['instance']}/{$usage['slot']}'.",
                    ['grantId' => $prepared->ref->id, 'expectedFileRef' => $usage['fileRef'], 'grantFileRef' => $rowFileRef],
                );
            }

            $nodeKey = "{$usage['locale']}|{$usage['nodeId']}|{$usage['locationHash']}";
            if (isset($matchedByNodeLoc[$nodeKey])) {
                throw new PublicationException(
                    'duplicate_grant_for_use',
                    409,
                    "Duplicate media grant provided for '{$usage['nodeId']}/{$usage['instance']}/{$usage['slot']}'.",
                    ['grantId' => $prepared->ref->id, 'nodeId' => $usage['nodeId'], 'instance' => $usage['instance']],
                );
            }

            $matchedByNodeLoc[$nodeKey] = [
                'grantId' => $prepared->ref->id,
                'version' => $prepared->ref->version,
                'locale' => $rowLocale,
                'nodeId' => $usage['nodeId'],
                'consumer' => $rowConsumer,
                'instance' => $usage['instance'],
                'slot' => $usage['slot'],
                'locationHash' => $rowLocHash,
                'fileRef' => $rowFileRef,
                'sourceVersion' => (int) $row->source_version,
                'useId' => $prepared->useId,
                'profile' => $prepared->profile,
                'sha256' => $prepared->sha256,
                'mimeType' => $prepared->mimeType,
                'sizeBytes' => $prepared->sizeBytes,
                'width' => $prepared->width,
                'height' => $prepared->height,
            ];
        }

        // 3. Carry forward grants from active manifest ONLY for exact still-present (locale, consumer, locationHash, fileRef) usages!
        if ($activeManifest !== null) {
            foreach ($activeManifest->grants as $existing) {
                $grantId = (string) ($existing['grantId'] ?? '');
                $version = (int) ($existing['version'] ?? 1);
                $exLocale = (string) ($existing['locale'] ?? $scope->locale);
                $exConsumer = (string) ($existing['consumer'] ?? '');
                $exLocHash = (string) ($existing['locationHash'] ?? '');
                $exFileRef = (string) ($existing['fileRef'] ?? '');
                if ($grantId === '' || $exConsumer === '' || $exLocHash === '' || $exFileRef === '') {
                    continue;
                }

                $consumerKey = "{$exLocale}|{$exConsumer}|{$exLocHash}";
                $usage = $usagesByConsumerLoc[$consumerKey] ?? null;
                if ($usage === null || $usage['fileRef'] !== $exFileRef) {
                    continue;
                }

                $nodeKey = "{$usage['locale']}|{$usage['nodeId']}|{$usage['locationHash']}";
                if (isset($matchedByNodeLoc[$nodeKey])) {
                    continue;
                }

                try {
                    [$source, $row] = $grantsRepo->pair($scope, new GrantRef($grantId, $version), null);
                    $grantsRepo->allowed($scope, $source, $row);
                } catch (Denied $e) {
                    throw new PublicationException(
                        $e->getMessage(),
                        $e->getCode() ?: 410,
                        "Retained media grant '{$grantId}' is no longer permitted: {$e->getMessage()}.",
                        ['grantId' => $grantId, 'fileRef' => $exFileRef],
                        $e,
                    );
                }

                if (
                    (string) $row->consumer !== $exConsumer
                    || (string) $row->location_hash !== $exLocHash
                    || (string) $row->file_ref !== $exFileRef
                    || (string) $row->locale !== $exLocale
                ) {
                    throw new PublicationException(
                        'grant_use_mismatch',
                        409,
                        "Retained media grant '{$grantId}' identity drifted from stored grant row.",
                        ['grantId' => $grantId],
                    );
                }

                $matchedByNodeLoc[$nodeKey] = [
                    'grantId' => $grantId,
                    'version' => $version,
                    'locale' => $exLocale,
                    'nodeId' => $usage['nodeId'],
                    'consumer' => $exConsumer,
                    'instance' => $usage['instance'],
                    'slot' => $usage['slot'],
                    'locationHash' => $exLocHash,
                    'fileRef' => $exFileRef,
                    'sourceVersion' => (int) $row->source_version,
                    'useId' => (string) $row->use_id,
                    'profile' => (string) $row->profile,
                    'sha256' => (string) $row->sha256,
                    'mimeType' => (string) $row->mime_type,
                    'sizeBytes' => (int) $row->size_bytes,
                    'width' => (int) $row->width,
                    'height' => (int) $row->height,
                ];
            }
        }

        // 4. Completeness check: EVERY candidate image usage MUST have its own verified placement-bound grant!
        foreach ($usagesByNodeLoc as $nodeKey => $usage) {
            if (!isset($matchedByNodeLoc[$nodeKey])) {
                throw new PublicationException(
                    'media_not_ready',
                    409,
                    "Image usage '{$usage['nodeId']}/{$usage['instance']}/{$usage['slot']}' (file '{$usage['fileRef']}') has no verified placement-bound grant.",
                    [
                        'nodeId' => $usage['nodeId'],
                        'instance' => $usage['instance'],
                        'slot' => $usage['slot'],
                        'locationHash' => $usage['locationHash'],
                        'fileRef' => $usage['fileRef'],
                    ],
                );
            }
        }

        return array_values($matchedByNodeLoc);
    }

    /**
     * @param array<string, Slot> $slots
     * @param list<array{instance: string, slot: string, fileRef: string}> $out
     */
    private function collectImageUsagesFromSlots(array $slots, array &$out): void
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $keys = array_keys($placement->overrides);
                sort($keys, SORT_STRING);
                foreach ($keys as $fieldId) {
                    $val = $placement->overrides[$fieldId];
                    if (is_array($val) && is_string($val['fileRef'] ?? null) && $val['fileRef'] !== '') {
                        $out[] = [
                            'instance' => $placement->instance,
                            'slot' => (string) $fieldId,
                            'fileRef' => $val['fileRef'],
                        ];
                    }
                }
                if ($placement->slots !== []) {
                    $this->collectImageUsagesFromSlots($placement->slots, $out);
                }
            }
        }
    }

    private function resolvePageConsumerId(SiteScope $scope, string $nodeId, string $slug): ?string
    {
        return app(PageConsumers::class)->resolve($scope, $nodeId, $slug)?->id;
    }

    /**
     * Collects all required external collection names referenced by candidate pages (T11-R1-07).
     *
     * @param array<string, array<string, Revision>> $afterRevs
     * @return list<string>
     */
    private function collectRequiredCollections(SiteScope $scope, array $afterRevs): array
    {
        $required = [];
        foreach ($afterRevs as $locales) {
            foreach ($locales as $rev) {
                if (!$rev->body instanceof PageBody) {
                    continue;
                }
                $refs = $this->collectReferences->handle($scope, new ValidatedDocument($rev->toDraftDocument(0), $rev->documentHash), $rev->key);
                foreach ($refs->entries as $entry) {
                    if ($entry->kind === 'collection') {
                        $parts = explode('/', $entry->target, 2);
                        $colName = count($parts) === 2 ? $parts[1] : $entry->target;
                        if ($colName !== '') {
                            $required[$colName] = true;
                        }
                    }
                }
                $this->collectPickupCollectionsFromSlots($rev->body->slots, $required);
            }
        }
        $names = array_keys($required);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param array<string, Slot> $slots
     * @param array<string, true> $required
     */
    private function collectPickupCollectionsFromSlots(array $slots, array &$required): void
    {
        $registry = function_exists('app') && app()->bound(BlockSnapshotRegistry::class)
            ? app(BlockSnapshotRegistry::class)
            : null;
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $provider = $registry?->forBlock($placement->type);
                if ($provider !== null) {
                    foreach ($provider->requiredCollections($placement) as $col) {
                        if ($col !== '') {
                            $required[$col] = true;
                        }
                    }
                }
                if ($placement->slots !== []) {
                    $this->collectPickupCollectionsFromSlots($placement->slots, $required);
                }
            }
        }
    }

    /** @param array<string, array<string, Revision>> $revisions */
    private function validateMenuUrls(array $revisions, RouteMap $routes): void
    {
        $hosts = array_fill_keys([$routes->canonicalDomain, ...$routes->domainAliases], true);
        $paths = [];
        foreach ($routes->entries as $entry) {
            // CompileRoutes has already checked that every redirect reaches a canonical route.
            if ($entry->kind === 'canonical' || $entry->kind === 'redirect') {
                $paths[$entry->normalizedPath] = true;
            }
        }
        foreach ($revisions as $locales) {
            foreach ($locales as $revision) {
                if (!$revision->body instanceof MenuBody) {
                    continue;
                }
                foreach ($revision->body->items as $item) {
                    if ($item->href === null) {
                        continue;
                    }
                    $url = parse_url($item->href);
                    if (!isset($hosts[rtrim(strtolower($url['host']), '.')])) {
                        continue;
                    }
                    try {
                        $path = CompileRoutes::normalizeRequestPath($url['path'] ?? '/')['normalized'];
                    } catch (PublicationException $e) {
                        throw new PublicationException('dangling_menu_target', 422, previous: $e);
                    }
                    if (!isset($paths[$path])) {
                        throw new PublicationException('dangling_menu_target', 422);
                    }
                }
            }
        }
    }

    private function resolveCanonicalDomain(SiteScope $scope): string
    {
        $row = DB::table('sit_sites')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->first(['canonical_domain']);

        return ($row !== null && is_string($row->canonical_domain) && $row->canonical_domain !== '')
            ? $row->canonical_domain
            : 'site.test';
    }

    /** @return list<string> */
    private function resolveSiteDomainAliases(SiteScope $scope, string $canonicalDomain): array
    {
        $canonicalLower = strtolower($canonicalDomain);
        $hosts = DB::table('sit_domains')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->pluck('host')
            ->all();

        $aliases = [];
        foreach ($hosts as $h) {
            if (is_string($h) && strtolower($h) !== $canonicalLower) {
                $aliases[] = strtolower($h);
            }
        }

        return array_values(array_unique($aliases));
    }
}
