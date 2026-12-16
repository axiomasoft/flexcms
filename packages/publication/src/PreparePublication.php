<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\MediaPublication\PreparedGrant;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Data\BeforeAfter;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ThemeSelection;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Prepares a deterministic, verified PublicationCandidate outside any write transaction (C4).
 * Reads ONE snapshot of active head, replaces ONLY revisions explicitly named in ChangeSet,
 * validates documents, references (N09), routes (C4), media grants (T10/C10), theme & release,
 * and never mutates pub_heads.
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

        // 1. Verify theme & release compatibility BEFORE loading candidate data.
        $this->verifyReleaseAndTheme($scope, $changeSet->release, $changeSet->theme);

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
        foreach ($changeSet->normalizedRevisions() as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $afterNodeMap[$nodeId][$locale] = $revNum;
            }
        }
        if ($afterNodeMap === []) {
            throw new PublicationException('empty_candidate', 422, 'Publication candidate has no revisions.');
        }

        // 4. Load immutable revisions for before & after (verifying document_hash on every revision).
        $beforeRevs = $this->loadRevisions($scope, $beforeNodeMap);
        $afterRevs = $this->loadRevisions($scope, $afterNodeMap);

        $revisionHashes = [];
        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                $revisionHashes[$nodeId][$locale] = $rev->documentHash;
            }
        }

        // 5. Validate every document in candidate against BlockRegistry, shared sections, locks & theme defaults.
        $sharedByLocale = $this->extractSharedSectionValues($afterRevs);
        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                try {
                    $this->validateDocument->handle(
                        $scope,
                        $viewer,
                        $rev->toDraftDocument(0),
                        $sharedByLocale[$locale] ?? [],
                        $changeSet->lockedValuesByInstance,
                        $changeSet->themeDefaultsByBlock,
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

        // 6. Verify all referenced media files have valid, unrevoked, C10-permitted grants (T10/C10).
        $manifestGrants = $this->resolveAndVerifyMediaGrants($scope, $afterRevs, $changeSet->grants, $activeManifest);

        // 7. Merge & verify external collection snapshots (e.g. Studio Pickup).
        $mergedSnapshots = $activeManifest !== null ? $activeManifest->snapshots : [];
        foreach ($changeSet->snapshots as $collectionName => $snapshotData) {
            if (($snapshotData['siteId'] ?? null) !== $scope->siteId || ($snapshotData['installationId'] ?? null) !== $scope->installationId) {
                throw new PublicationException(
                    'snapshot_scope_mismatch',
                    403,
                    "Snapshot '{$collectionName}' does not belong to current SiteScope.",
                    ['collection' => $collectionName],
                );
            }
            $mergedSnapshots[(string) $collectionName] = $snapshotData;
        }
        ksort($mergedSnapshots, SORT_STRING);

        $sourceVersions = [
            'release' => $changeSet->release,
            'theme' => $changeSet->theme,
        ];
        foreach ($mergedSnapshots as $colName => $snap) {
            if (is_string($snap['sourceDigest'] ?? null)) {
                $sourceVersions['snapshot:'.$colName] = $snap['sourceDigest'];
            }
            if ($this->snapshotVerifier !== null) {
                $check = $this->snapshotVerifier->confirm($scope, $viewer, $colName, $snap);
                if ($check['status'] !== 'unchanged') {
                    throw new PublicationException(
                        $check['status'] === 'denied' ? 'forbidden' : 'source_changed',
                        $check['status'] === 'denied' ? 403 : 409,
                        "External snapshot '{$colName}' check failed: {$check['status']}.",
                        ['collection' => $colName, 'check' => $check],
                    );
                }
            }
        }
        foreach ($manifestGrants as $g) {
            $sourceVersions['grant:'.$g['grantId']] = $g['version'].':'.$g['sha256'];
        }

        // 8. Run CompareImpact (full N09 cms_references vs tree parity + linked/changed + exceptions).
        $impact = $this->compareImpact->handle(
            $scope,
            $viewer,
            new BeforeAfter(
                baseGeneration: $head->generation,
                beforeRevisions: $beforeRevs,
                afterRevisions: $afterRevs,
                lockedValuesByInstance: $changeSet->lockedValuesByInstance,
                themeDefaultsByBlock: $changeSet->themeDefaultsByBlock,
                sourceVersions: $sourceVersions,
                verifyIndex: true,
            ),
        );

        // 9. Compile & validate routes (system prefixes, catalog subtrees, NFC, redirects, cycles, sitemap).
        $canonicalDomain = $changeSet->canonicalDomain ?? $this->resolveCanonicalDomain($scope);
        $previousRoutes = ($changeSet->preservePreviousRoutes && $activeManifest !== null) ? $activeManifest->routes : [];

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
                domainAliases: $changeSet->domainAliases,
                catalogAdapter: $changeSet->catalogAdapter,
            ),
        );

        // 10. Assemble immutable Manifest and deterministic hashes.
        $assets = $changeSet->assets !== [] ? $changeSet->assets : [
            'releaseId' => $changeSet->release,
            'registryRelease' => $this->registry->releaseId,
            'manifest' => $this->registry->assets->toArray(),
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
            snapshots: $mergedSnapshots,
            activeExtensions: $activeExtensions,
            grants: $manifestGrants,
            assets: $assets,
            fallbackPackages: $fallbackPackages,
        );

        $candidateId = 'manifest-'.substr(CanonicalJson::hash([$manifest->manifestHash, $impact->impactHash]), 0, 16).'-g'.$nextGeneration;
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-g'.$nextGeneration;

        // Input hash matches 04-publication.md: installation, site, purpose, baseGeneration, explicit revisions, refs.
        $inputHash = self::computeInputHash(
            scope: $scope,
            purpose: $changeSet->purpose,
            baseGeneration: $head->generation,
            revisions: $changeSet->normalizedRevisions(),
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

    public function verifyReleaseAndTheme(SiteScope $scope, string $release, string $theme): void
    {
        if (!isset($this->registry->themes[$theme])) {
            throw new PublicationException(
                'theme_not_available',
                422,
                "Theme '{$theme}' is not registered in release '{$this->registry->releaseId}'.",
                ['theme' => $theme, 'release' => $release],
            );
        }

        // Verify BuildLayers succeeds for this site and theme without falling back to an arbitrary theme.
        try {
            $this->buildLayers->handle($scope, new ThemeSelection($theme), $this->registry);
        } catch (\DomainException $e) {
            throw new PublicationException(
                'theme_layer_error',
                422,
                $e->getMessage(),
                ['theme' => $theme],
                $e,
            );
        }

        // Check incompatible release override errors in registry compatibility entries if present.
        if (property_exists($this->registry, 'incompatibleOverrides') && $this->registry->incompatibleOverrides !== []) {
            throw new PublicationException(
                'incompatible_release_override',
                409,
                'Release contains incompatible template overrides.',
                ['release' => $release],
            );
        }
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
     * @param array<string, array<string, Revision>> $revs
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function extractSharedSectionValues(array $revs): array
    {
        $out = [];
        foreach ($revs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if ($rev->body instanceof SectionBody) {
                    $out[$locale][$nodeId] = $rev->body->values;
                }
            }
        }

        return $out;
    }

    /**
     * Verifies every fileRef in candidate pages has a valid, unrevoked, C10-permitted grant.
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
        // Collect all referenced fileRefs across all candidate pages.
        $referencedFiles = [];
        foreach ($afterRevs as $locales) {
            foreach ($locales as $rev) {
                if (!$rev->body instanceof PageBody) {
                    continue;
                }
                $refs = $this->collectReferences->handle($scope, new ValidatedDocument($rev->toDraftDocument(0), $rev->documentHash), $rev->key);
                foreach ($refs->entries as $entry) {
                    if ($entry->kind === 'file') {
                        $referencedFiles[$entry->target] = true;
                    }
                }
            }
        }

        // Index selected PreparedGrants by fileRef and verify each against mga_sources / mga_grants / RestrictionJournal.
        $grantsByFile = [];
        $manifestGrants = [];
        $grantsRepo = app()->bound(RestrictionJournal::class)
            ? new Grants(app(RestrictionJournal::class))
            : null;

        foreach ($selectedGrants as $prepared) {
            $fileRef = null;
            $sourceVersion = 1;
            if ($grantsRepo !== null) {
                try {
                    [$source, $row] = $grantsRepo->pair($scope, $prepared->ref, null);
                    $grantsRepo->allowed($scope, $source, $row);
                    $fileRef = (string) $row->file_ref;
                    $sourceVersion = (int) $row->source_version;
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
            } else {
                $row = DB::table('mga_grants')
                    ->where($scope->key()->columns())
                    ->where('grant_id', $prepared->ref->id)
                    ->where('version', $prepared->ref->version)
                    ->first(['file_ref', 'source_version']);
                if ($row === null) {
                    throw new PublicationException('hidden', 404, "Media grant '{$prepared->ref->id}' not found.");
                }
                $fileRef = (string) $row->file_ref;
                $sourceVersion = (int) $row->source_version;
            }

            $grantsByFile[$fileRef] = true;
            $manifestGrants[$prepared->ref->id] = [
                'grantId' => $prepared->ref->id,
                'version' => $prepared->ref->version,
                'fileRef' => $fileRef,
                'sourceVersion' => $sourceVersion,
                'useId' => $prepared->useId,
                'profile' => $prepared->profile,
                'sha256' => $prepared->sha256,
                'mimeType' => $prepared->mimeType,
                'sizeBytes' => $prepared->sizeBytes,
                'width' => $prepared->width,
                'height' => $prepared->height,
            ];
        }

        // Carry forward grants from active manifest for files still referenced (verifying they were NOT revoked!).
        if ($activeManifest !== null) {
            foreach ($activeManifest->grants as $existing) {
                $fileRef = (string) ($existing['fileRef'] ?? '');
                $grantId = (string) ($existing['grantId'] ?? '');
                if ($fileRef === '' || !isset($referencedFiles[$fileRef]) || isset($grantsByFile[$fileRef])) {
                    continue;
                }
                if ($grantsRepo !== null && $grantId !== '') {
                    $ref = new \FlexCMS\MediaPublication\GrantRef($grantId, (int) ($existing['version'] ?? 1));
                    try {
                        [$source, $row] = $grantsRepo->pair($scope, $ref, null);
                        $grantsRepo->allowed($scope, $source, $row);
                    } catch (Denied $e) {
                        throw new PublicationException(
                            $e->getMessage(),
                            $e->getCode() ?: 410,
                            "Retained media grant '{$grantId}' is no longer permitted: {$e->getMessage()}.",
                            ['grantId' => $grantId, 'fileRef' => $fileRef],
                            $e,
                        );
                    }
                }
                $grantsByFile[$fileRef] = true;
                $manifestGrants[$grantId] = $existing;
            }
        }

        // Every referenced file MUST have a verified grant (unready/missing derivative blocks publish!).
        foreach (array_keys($referencedFiles) as $fileRef) {
            if (!isset($grantsByFile[$fileRef])) {
                throw new PublicationException(
                    'media_not_ready',
                    409,
                    "Referenced image '{$fileRef}' has no verified prepared grant.",
                    ['fileRef' => $fileRef],
                );
            }
        }

        return array_values($manifestGrants);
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
}
