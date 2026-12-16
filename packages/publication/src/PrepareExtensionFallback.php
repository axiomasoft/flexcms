<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Publication\Data\BeforeAfter;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Prepares a strictly bounded fallback PublicationCandidate when an administrator disables
 * a published extension package (C5 / C9 / T17 handoff):
 * - Requires narrow `extensions.disable` right (NOT general publish!).
 * - Keeps ALL node revisions, routes, grants, and snapshots identical (never promotes drafts!).
 * - Marks ONLY the specified package in `fallbackPackages` so published placements render the host fallback view.
 */
final class PrepareExtensionFallback
{
    public function __construct(
        private readonly GenerationRows $generations,
        private readonly DocumentRows $documentRows,
        private readonly CompareImpact $compareImpact,
        private readonly CandidateStore $candidates,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
    ) {}

    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        FallbackRequest $request,
        int $ttlSeconds = 300,
    ): PublicationCandidate {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'extensions_disable');
        $permVersion = $this->authorizer->snapshotPermissionVersion($scope, $viewer, 'extensions_disable');

        $head = $this->generations->head($scope);
        if ($head->generation === null || $head->generation !== $request->expectedGeneration) {
            throw new PublicationException(
                'head_changed',
                409,
                sprintf(
                    'Expected head g%d for extension fallback, got %s.',
                    $request->expectedGeneration,
                    $head->label() ?? 'null',
                ),
            );
        }

        $active = $this->generations->load($scope, $head);
        if ($active === null) {
            throw new PublicationException('generation_not_found', 404, 'Active manifest missing.');
        }

        $nextGen = $active->generation + 1;

        // Re-tag routes to nextGen without changing ANY route path/owner/target/kind/indexable!
        $nextRoutes = array_map(
            static fn (RouteEntry $r): RouteEntry => new RouteEntry(
                siteId: $r->siteId,
                locale: $r->locale,
                generation: $nextGen,
                normalizedPath: $r->normalizedPath,
                owner: $r->owner,
                target: $r->target,
                kind: $r->kind,
                indexable: $r->indexable,
            ),
            $active->routes,
        );

        $fallbackPackages = $active->fallbackPackages;
        $fallbackPackages[$request->package] = $request->fallbackVariant;

        // Node revisions, snapshots, grants, theme, release, assets remain IDENTICAL!
        $nextManifest = Manifest::create(
            installationId: $active->installationId,
            siteId: $active->siteId,
            locale: $active->locale,
            generation: $nextGen,
            baseGeneration: $active->generation,
            release: $active->release,
            theme: $active->theme,
            nodes: $active->nodes,
            routes: $nextRoutes,
            snapshots: $active->snapshots,
            activeExtensions: $active->activeExtensions,
            grants: $active->grants,
            assets: $active->assets,
            fallbackPackages: $fallbackPackages,
        );

        // Load unchanged revisions and run CompareImpact so N09 reference parity is still verified.
        $revs = [];
        $revHashes = [];
        foreach ($active->nodes as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $rev = $this->documentRows->read(
                    $scope,
                    new RevisionKey(new DocumentKey($scope, (string) $nodeId, (string) $locale), (int) $revNum),
                );
                $revs[$nodeId][$locale] = $rev;
                $revHashes[$nodeId][$locale] = $rev->documentHash;
            }
        }

        $impact = $this->compareImpact->handle(
            $scope,
            $viewer,
            new BeforeAfter(
                baseGeneration: $active->generation,
                beforeRevisions: $revs,
                afterRevisions: $revs,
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
            canonicalDomain: '',
            domainAliases: [],
            reservedSubtrees: [],
            sitemap: [],
            routesHash: CanonicalJson::hash(array_map(static fn (RouteEntry $e): array => $e->toArray(), $nextRoutes)),
        );

        $candidateId = 'manifest-'.substr($nextManifest->manifestHash, 0, 16).'-g'.$nextGen;
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-g'.$nextGen;

        $changeSet = new ChangeSet(
            baseGeneration: $active->generation,
            revisions: [],
            theme: $active->theme,
            release: $active->release,
            purpose: 'extension_fallback',
            activeExtensions: $active->activeExtensions,
            assets: $active->assets,
        );

        $inputHash = PreparePublication::computeInputHash(
            scope: $scope,
            purpose: 'extension_fallback',
            baseGeneration: $active->generation,
            revisions: [],
            impactRef: $impactRef,
            manifestRef: $candidateId,
        );

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $candidate = new PublicationCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: $scope,
            ownerId: $principal->principalId(),
            permissionVersion: $permVersion,
            release: $active->release,
            theme: $active->theme,
            baseGeneration: $active->generation,
            nextGeneration: $nextGen,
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
}
