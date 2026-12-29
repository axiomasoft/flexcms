<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\BeforeAfter;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\ReleaseCandidate;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\ContentBridge;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ScopeContext;

/**
 * Prepares a strictly bounded fallback PublicationCandidate when an administrator disables
 * a published extension package (C5 / C9 / T17 handoff):
 * - Requires narrow `extensions_disable` right (NOT general publish!).
 * - Restricts fallback strictly to packages that actually own published placements in the active generation (T11-R1-15).
 * - Keeps ALL node revisions, routes, grants, and snapshots identical (never promotes drafts!).
 * - Marks ONLY the specified package in `fallbackPackages` so published placements render the host fallback view.
 */
final class PrepareExtensionFallback
{
    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly DocumentRepository $documentRows,
        private readonly CompareImpact $compareImpact,
        private readonly CandidateStore $candidates,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer,
    ) {}

    public function handle(
        object $scope,
        object $viewer,
        FallbackRequest $request,
        int $ttlSeconds = 300,
    ): ReleaseCandidate {
        $ctx = ScopeContext::from($scope);
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'extensions_disable');
        $permVersion = $this->authorizer->snapshotPermissionVersion($scope, $viewer, 'extensions_disable');

        $head = $this->releases->head($scope);
        if ($head->releaseNo === null || $head->releaseNo !== $request->expectedReleaseNo) {
            throw new PublicationException(
                'head_changed',
                409,
                sprintf(
                    'Expected head r%d for extension fallback, got %s.',
                    $request->expectedReleaseNo,
                    $head->label() ?? 'null',
                ),
            );
        }

        $active = $this->releases->load($scope, $head);
        if (! $active instanceof Manifest) {
            throw new PublicationException('release_not_found', 404, 'Active manifest missing.');
        }

        $revs = [];
        $revHashes = [];
        foreach ($active->documents as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $rev = ContentBridge::readRevision(
                    $this->documentRows,
                    $scope,
                    new RevisionKey(ContentBridge::documentKey($scope, $nodeId, $locale), $revNum),
                );
                $revs[$nodeId][$locale] = $rev;
                $revHashes[$nodeId][$locale] = $rev->documentHash;
            }
        }

        // T11-R1-15: Reject packages not present in activeExtensions OR having zero published placements!
        $packageBlockTypes = [];
        foreach ($active->activeExtensions as $ext) {
            if (($ext['package'] ?? null) === $request->package && is_string($ext['blockType'] ?? null) && $ext['blockType'] !== '') {
                $packageBlockTypes[$ext['blockType']] = true;
            }
        }
        if ($packageBlockTypes === []) {
            throw new PublicationException(
                'unknown_extension_package',
                422,
                "Extension package '{$request->package}' is not active in published generation g{$active->generation}.",
                ['package' => $request->package, 'generation' => $active->generation],
            );
        }

        $matchedInstances = [];
        foreach ($revs as $locales) {
            foreach ($locales as $rev) {
                if ($rev->body instanceof PageBody) {
                    $this->findMatchingPlacements($rev->body->slots, $packageBlockTypes, $matchedInstances);
                }
            }
        }
        if ($matchedInstances === []) {
            throw new PublicationException(
                'extension_not_used_in_publication',
                422,
                "Extension package '{$request->package}' has no published placements in generation g{$active->generation}.",
                ['package' => $request->package, 'generation' => $active->generation],
            );
        }

        $nextReleaseNo = $active->releaseNo + 1;

        $nextRoutes = array_map(
            static fn (RouteEntry $r): RouteEntry => new RouteEntry(
                siteId: $r->siteId,
                locale: $r->locale,
                normalizedPath: $r->normalizedPath,
                owner: $r->owner,
                target: $r->target,
                kind: $r->kind,
                indexable: $r->indexable,
                releaseNo: $nextReleaseNo,
            ),
            $active->routes,
        );

        $fallbackPackages = $active->fallbackPackages;
        $fallbackPackages[$request->package] = $request->fallbackVariant;

        $nextManifest = Manifest::create(
            installationId: $active->installationId,
            siteId: $active->siteId,
            locale: $active->locale,
            releaseNo: $nextReleaseNo,
            baseReleaseNo: $active->releaseNo,
            release: $active->release,
            theme: $active->theme,
            documents: $active->documents,
            routes: $nextRoutes,
            snapshots: $active->snapshots,
            activeExtensions: $active->activeExtensions,
            placements: $active->placements,
            assets: $active->assets,
            fallbackPackages: $fallbackPackages,
            lockedValues: $active->lockedValues,
            themeDefaults: $active->themeDefaults,
            reservedSubtrees: $active->reservedSubtrees,
            domainAliases: $active->domainAliases,
            canonicalDomain: $active->canonicalDomain,
            supportedLocales: $active->supportedLocales,
        );

        $impact = $this->compareImpact->handle(
            $scope,
            $viewer,
            new BeforeAfter(
                baseGeneration: $active->releaseNo,
                beforeRevisions: $revs,
                afterRevisions: $revs,
                lockedValuesByInstance: $active->lockedValues,
                themeDefaultsByBlock: $active->themeDefaults,
                sourceVersions: [
                    'fallbackPackage' => $request->package.':'.$request->fallbackVariant,
                    'release' => $active->release,
                    'theme' => $active->theme,
                ],
                verifyIndex: true,
            ),
        );

        $externalToLocale = [];
        foreach ($nextRoutes as $r) {
            $externalToLocale[$r->normalizedPath] = $r->locale;
        }
        $routeMap = new RouteMap(
            entries: $nextRoutes,
            externalPathToLocale: $externalToLocale,
            canonicalDomain: $active->canonicalDomain,
            domainAliases: $active->domainAliases,
            reservedSubtrees: $active->reservedSubtrees,
            sitemap: [],
            routesHash: CanonicalJson::hash(array_map(static fn (RouteEntry $e): array => $e->toArray(), $nextRoutes)),
        );

        $candidateId = 'manifest-'.substr($nextManifest->manifestHash, 0, 16).'-r'.$nextReleaseNo;
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-r'.$nextReleaseNo;

        $changeSet = new ChangeSet(
            baseGeneration: $active->releaseNo,
            revisions: [],
            theme: $active->theme,
            release: $active->release,
            purpose: 'extension_fallback',
            lockedValuesByInstance: $active->lockedValues,
            themeDefaultsByBlock: $active->themeDefaults,
            activeExtensions: $active->activeExtensions,
            canonicalDomain: $active->canonicalDomain !== '' ? $active->canonicalDomain : null,
            domainAliases: $active->domainAliases,
            assets: $active->assets,
            supportedLocales: $active->supportedLocales,
        );

        $inputHash = PrepareRelease::computeInputHash(
            scope: $scope,
            purpose: 'extension_fallback',
            baseReleaseNo: $active->releaseNo,
            revisions: [],
            impactRef: $impactRef,
            manifestRef: $candidateId,
        );

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $candidate = new ReleaseCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: $ctx,
            ownerId: $principal->principalId(),
            permissionVersion: $permVersion,
            release: $active->release,
            theme: $active->theme,
            baseReleaseNo: $active->releaseNo,
            nextReleaseNo: $nextReleaseNo,
            changeSet: $changeSet,
            manifest: $nextManifest,
            impact: $impact,
            routeMap: $routeMap,
            inputHash: $inputHash,
            preparedAt: $now,
            expiresAt: $now->modify("+{$ttlSeconds} seconds"),
            sessionId: $request->sessionId,
            revisionHashes: $revHashes,
            fallbackPackage: $request->package,
        );

        $this->candidates->put($candidate);

        return $candidate;
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  array<string, true>  $blockTypes
     * @param  list<string>  $matched
     */
    private function findMatchingPlacements(array $slots, array $blockTypes, array &$matched): void
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if (isset($blockTypes[$placement->type])) {
                    $matched[] = $placement->instance;
                }
                if ($placement->slots !== []) {
                    $this->findMatchingPlacements($placement->slots, $blockTypes, $matched);
                }
            }
        }
    }
}
