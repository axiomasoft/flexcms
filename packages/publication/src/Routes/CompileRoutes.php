<?php

declare(strict_types=1);

namespace Flex\Publication\Routes;

use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\CatalogRouteAdapter;
use Flex\Publication\Data\RouteContribution;
use Flex\Publication\Data\RouteContributions;
use Flex\Publication\Data\RouteEntry;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\CanonicalJson;
use Illuminate\Routing\Router;

/**
 * Compiles and validates the complete URL route map for a publication generation (C4 / J4).
 * Delegates path/locale normalization to RouteNormalizer and catalog adapter
 * verification to RouteCatalogVerifier.
 */
final readonly class CompileRoutes
{
    public const int MAX_PATH_BYTES = RouteNormalizer::MAX_PATH_BYTES;

    /** @var list<string> */
    public const array SYSTEM_PREFIXES = RouteNormalizer::SYSTEM_PREFIXES;

    /** @var list<string> */
    public const array DEFAULT_ENTITY_VERIFIED_OWNERS = ['store.catalog'];

    /**
     * @param  list<string>  $entityVerifiedOwners
     */
    public function __construct(
        private array $entityVerifiedOwners = self::DEFAULT_ENTITY_VERIFIED_OWNERS,
        private ?Router $router = null,
    ) {}

    /**
     * @param  list<string>  $extraPrefixes
     * @return list<string>
     */
    public static function collectReservedPrefixes(array $extraPrefixes = [], ?Router $router = null): array
    {
        return RouteNormalizer::collectReservedPrefixes($extraPrefixes, $router);
    }

    /**
     * @return array{normalized: string, redirectNeeded: bool, rawPath: string}
     */
    public static function normalizeRequestPath(string $rawUri): array
    {
        return RouteNormalizer::normalizeRequestPath($rawUri);
    }

    public static function normalizeCmsSegment(string $segment): string
    {
        return RouteNormalizer::normalizeCmsSegment($segment);
    }

    public static function encodeCanonicalPath(string $normalizedPath): string
    {
        return RouteNormalizer::encodeCanonicalPath($normalizedPath);
    }

    /**
     * @param  list<string>  $supportedLocales
     */
    public static function detectLocale(string $normalizedPath, string $defaultLocale, array $supportedLocales = ['ru', 'en']): string
    {
        return RouteNormalizer::detectLocale($normalizedPath, $defaultLocale, $supportedLocales);
    }

    /**
     * @param  list<RouteEntry>  $entries
     * @param  array<string, array{entityType: string, entityId: string, locale: string, canonicalSlug: string}>  $catalogVerifications
     * @param  list<string>  $reservedSubtrees
     */
    public static function reverifyCatalogBeforeCommit(
        ExecutionContext $scope,
        array $entries,
        array $catalogVerifications,
        CatalogRouteAdapter $adapter,
        array $reservedSubtrees = [],
    ): void {
        RouteCatalogVerifier::reverifyBeforeCommit($scope, $entries, $catalogVerifications, $adapter, $reservedSubtrees);
    }

    /**
     * Clean-slate v2 route compilation from document metadata arrays (`slug`, `parentId`, `seo`).
     * Enforces 1536B NFC, no cross-locale collisions, no redirect chains/cycles, and `gone` (410).
     *
     * @param  array<string, array<string, array{slug: string, parentId: ?string, seo: array<string, mixed>}>>  $pages
     */
    public function compileDocumentRoutes(
        ExecutionContext $scope,
        array $pages,
        RouteContributions $contributions,
    ): RouteMap {
        $releaseNo = $contributions->releaseNo;
        $supportedLocales = array_values(array_unique([$scope->locale, ...$contributions->supportedLocales]));
        $reservedPrefixes = RouteNormalizer::collectReservedPrefixes($contributions->reservedPrefixes, $this->router);

        $reservedSubtrees = [];
        foreach ([...$contributions->previousReservedSubtrees, ...$contributions->reservedSubtrees] as $sub) {
            $reservedSubtrees[] = RouteNormalizer::normalizeRequestPath($sub)['normalized'];
        }
        $reservedSubtrees = array_values(array_unique($reservedSubtrees));
        sort($reservedSubtrees, SORT_STRING);

        /** @var array<string, RouteEntry> $byExternalPath */
        $byExternalPath = [];
        /** @var array<string, RouteEntry> $canonicalByTarget */
        $canonicalByTarget = [];
        /** @var array<string, string> $explicitRedirectGraph */
        $explicitRedirectGraph = [];

        foreach ($contributions->entries as $contrib) {
            $norm = RouteNormalizer::normalizeRequestPath($contrib->path);
            if ($norm['redirectNeeded']) {
                throw new PublicationException('non_canonical_contribution_path', 422, "Route contribution path '{$contrib->path}' must already be NFC and without trailing slash.");
            }
            $path = $norm['normalized'];
            RouteNormalizer::assertNotSystemPrefix($path, $reservedPrefixes);

            if ($contrib->kind === 'redirect' && $contrib->redirectToPath !== null) {
                $explicitRedirectGraph[$path] = RouteNormalizer::normalizeRequestPath($contrib->redirectToPath)['normalized'];
            }

            $this->registerRouteEntry(new RouteEntry(
                siteId: $scope->scope->scopeId,
                locale: $contrib->locale,
                normalizedPath: $path,
                owner: $contrib->owner,
                target: $contrib->target,
                kind: $contrib->kind,
                indexable: $contrib->kind === 'canonical' && $contrib->indexable,
                releaseNo: $releaseNo,
            ), $byExternalPath, $canonicalByTarget);
        }

        $this->assertNoRedirectCycles($explicitRedirectGraph);

        // Compile page canonical routes per locale.
        $pagesByLocale = [];
        foreach ($pages as $docId => $locales) {
            foreach ($locales as $locale => $meta) {
                $pagesByLocale[$locale][$docId] = $meta;
            }
        }
        $locales = array_keys($pagesByLocale);
        sort($locales, SORT_STRING);
        foreach ($locales as $locale) {
            $localePages = $pagesByLocale[$locale];
            $docIds = array_keys($localePages);
            sort($docIds, SORT_STRING);
            foreach ($docIds as $docId) {
                $meta = $localePages[$docId];
                $path = $this->computeDocumentPagePath($scope->locale, $locale, $docId, $localePages);
                RouteNormalizer::assertNotSystemPrefix($path, $reservedPrefixes);
                RouteNormalizer::assertNotReservedSubtree($path, $reservedSubtrees);
                RouteNormalizer::assertUnambiguousLocale($path, $locale, $scope->locale, $supportedLocales);
                $seo = $meta['seo'];
                $this->registerRouteEntry(new RouteEntry(
                    siteId: $scope->scope->scopeId,
                    locale: $locale,
                    normalizedPath: $path,
                    owner: 'cms.content',
                    target: $docId,
                    kind: 'canonical',
                    indexable: ! array_key_exists('index', $seo) || (bool) $seo['index'],
                    releaseNo: $releaseNo,
                ), $byExternalPath, $canonicalByTarget);
            }
        }

        foreach ($contributions->goneEntries as $gone) {
            $norm = RouteNormalizer::normalizeRequestPath($gone['path'])['normalized'];
            RouteNormalizer::assertNotSystemPrefix($norm, $reservedPrefixes);
            if (isset($byExternalPath[$norm])) {
                throw new PublicationException('route_conflict', 409, "Gone path '{$norm}' conflicts with active route.", ['path' => $norm]);
            }
            $byExternalPath[$norm] = new RouteEntry($scope->scope->scopeId, $gone['locale'], $releaseNo, $norm, $gone['owner'], $gone['target'], 'gone', false);
        }

        // Verify all redirects point directly to a canonical in the same release (0 chains!).
        $redirectPairs = [];
        foreach ($byExternalPath as $entry) {
            if ($entry->kind === 'redirect') {
                $targetKey = "{$entry->locale}|{$entry->owner}|{$entry->target}";
                $canonical = $canonicalByTarget[$targetKey] ?? null;
                if ($canonical === null) {
                    throw new PublicationException('missing_canonical', 422, "Redirect '{$entry->normalizedPath}' has no canonical target for {$targetKey}.");
                }
                if ($canonical->normalizedPath === $entry->normalizedPath) {
                    throw new PublicationException('redirect_cycle', 409, "Redirect '{$entry->normalizedPath}' loops onto itself.");
                }
                $redirectPairs[$entry->normalizedPath] = $canonical->normalizedPath;
            }
        }
        $this->assertNoRedirectCycles($redirectPairs);

        $entries = array_values($byExternalPath);
        usort($entries, static function (RouteEntry $a, RouteEntry $b): int {
            $cmp = strcmp($a->locale, $b->locale);

            return $cmp !== 0 ? $cmp : strcmp($a->normalizedPath, $b->normalizedPath);
        });

        $externalPathToLocale = [];
        $sitemap = [];
        $domain = rtrim(strtolower($contributions->canonicalDomain), '/');
        foreach ($entries as $entry) {
            $externalPathToLocale[$entry->normalizedPath] = $entry->locale;
            if ($entry->kind === 'canonical' && $entry->indexable) {
                $sitemap[] = [
                    'path' => $entry->normalizedPath,
                    'canonicalUrl' => 'https://'.$domain.RouteNormalizer::encodeCanonicalPath($entry->normalizedPath),
                    'locale' => $entry->locale,
                    'owner' => $entry->owner,
                    'target' => $entry->target,
                ];
            }
        }

        return new RouteMap(
            entries: $entries,
            externalPathToLocale: $externalPathToLocale,
            canonicalDomain: $domain,
            domainAliases: array_values(array_unique(array_map(strtolower(...), $contributions->domainAliases))),
            reservedSubtrees: $reservedSubtrees,
            sitemap: $sitemap,
            routesHash: CanonicalJson::hash(array_map(static fn (RouteEntry $e): array => $e->toArray(), $entries)),
        );
    }

    /**
     * Compiles the full route table for a candidate release.
     *
     * @param  array<string, array<string, Revision>>  $candidateNodes  nodeId => locale => Revision
     */
    public function handle(
        ExecutionContext $scope,
        array $candidateNodes,
        RouteContributions $contributions,
    ): RouteMap {
        $releaseNo = $contributions->releaseNo;
        $supportedLocales = array_values(array_unique([$scope->locale, ...$contributions->supportedLocales]));
        $reservedPrefixes = RouteNormalizer::collectReservedPrefixes($contributions->reservedPrefixes, $this->router);

        $rawSubtrees = $contributions->releaseReservedSubtrees
            ? $contributions->reservedSubtrees
            : [...$contributions->previousReservedSubtrees, ...$contributions->reservedSubtrees];
        $reservedSubtrees = [];
        foreach ($rawSubtrees as $sub) {
            $reservedSubtrees[] = RouteNormalizer::normalizeRequestPath($sub)['normalized'];
        }
        $reservedSubtrees = array_values(array_unique($reservedSubtrees));
        sort($reservedSubtrees, SORT_STRING);

        $updatedOwners = ['cms.content' => true];
        foreach ($contributions->replacedRouteOwners as $owner) {
            $updatedOwners[$owner] = true;
        }
        foreach ($contributions->entries as $contrib) {
            $updatedOwners[$contrib->owner] = true;
        }

        /** @var array<string, RouteEntry> $byExternalPath */
        $byExternalPath = [];
        /** @var array<string, RouteEntry> $canonicalByTarget */
        $canonicalByTarget = [];
        /** @var array<string, string> $explicitRedirectGraph */
        $explicitRedirectGraph = [];

        foreach ($contributions->previousRoutes as $prev) {
            if (isset($updatedOwners[$prev->owner])) {
                continue;
            }
            RouteNormalizer::assertNotSystemPrefix($prev->normalizedPath, $reservedPrefixes);
            RouteNormalizer::assertUnambiguousLocale($prev->normalizedPath, $prev->locale, $scope->locale, $supportedLocales);
            $this->registerRouteEntry(new RouteEntry(
                siteId: $scope->scope->scopeId,
                locale: $prev->locale,
                normalizedPath: $prev->normalizedPath,
                owner: $prev->owner,
                target: $prev->target,
                kind: $prev->kind,
                indexable: $prev->kind === 'canonical' && $prev->indexable,
                releaseNo: $releaseNo,
            ), $byExternalPath, $canonicalByTarget);
        }

        $catalogEntriesByEntity = [];
        $nonCatalogContribs = [];
        foreach ($contributions->entries as $contrib) {
            $norm = RouteNormalizer::normalizeRequestPath($contrib->path);
            if ($norm['redirectNeeded']) {
                throw new PublicationException('non_canonical_contribution_path', 422, "Route contribution path '{$contrib->path}' must already be NFC and without trailing slash.");
            }
            $path = $norm['normalized'];
            RouteNormalizer::assertNotSystemPrefix($path, $reservedPrefixes);

            if ($contrib->kind === 'redirect' && $contrib->redirectToPath !== null) {
                $explicitRedirectGraph[$path] = RouteNormalizer::normalizeRequestPath($contrib->redirectToPath)['normalized'];
            }

            if (in_array($contrib->owner, $this->entityVerifiedOwners, true) && ($contrib->entityId !== null || $contrib->entityType !== null)) {
                if ($contrib->entityId === null || $contrib->entityId === '' || $contrib->entityType === null || $contrib->entityType === '') {
                    throw new PublicationException('catalog_entity_missing', 422, "Entity-verified route '{$path}' requires explicit entityType and entityId.");
                }
                if ($contrib->target !== $contrib->entityId) {
                    throw new PublicationException('catalog_target_mismatch', 409, "Entity-verified route '{$path}' target '{$contrib->target}' does not match entityId '{$contrib->entityId}'.", ['path' => $path, 'target' => $contrib->target, 'entityId' => $contrib->entityId]);
                }
                $catalogEntriesByEntity["{$contrib->locale}|{$contrib->entityType}|{$contrib->entityId}"][] = ['path' => $path, 'contrib' => $contrib];
            } else {
                $nonCatalogContribs[] = ['path' => $path, 'contrib' => $contrib];
            }
        }

        $this->assertNoRedirectCycles($explicitRedirectGraph);

        foreach ($nonCatalogContribs as $item) {
            /** @var RouteContribution $contrib */
            $contrib = $item['contrib'];
            $this->registerRouteEntry(new RouteEntry(
                siteId: $scope->scope->scopeId,
                locale: $contrib->locale,
                normalizedPath: $item['path'],
                owner: $contrib->owner,
                target: $contrib->target,
                kind: $contrib->kind,
                indexable: $contrib->kind === 'canonical' && $contrib->indexable,
                releaseNo: $releaseNo,
            ), $byExternalPath, $canonicalByTarget);
        }

        if ($catalogEntriesByEntity !== []) {
            if (! $contributions->catalogAdapter instanceof CatalogRouteAdapter) {
                throw new PublicationException('catalog_adapter_unavailable', 503, 'CatalogRouteAdapter is required to verify store.catalog route contributions.');
            }
            foreach ($catalogEntriesByEntity as $groupKey => $items) {
                [$locale, $entityType, $entityId] = explode('|', $groupKey, 3);
                $verifiedTarget = RouteCatalogVerifier::verifyEntityGroup($scope, $contributions->catalogAdapter, $locale, $entityType, $entityId, $items, $reservedSubtrees);
                foreach ($items as $item) {
                    /** @var RouteContribution $c */
                    $c = $item['contrib'];
                    $this->registerRouteEntry(new RouteEntry(
                        siteId: $scope->scope->scopeId,
                        locale: $c->locale,
                        normalizedPath: $item['path'],
                        owner: $c->owner,
                        target: $verifiedTarget,
                        kind: $c->kind,
                        indexable: $c->kind === 'canonical' && $c->indexable,
                        releaseNo: $releaseNo,
                    ), $byExternalPath, $canonicalByTarget);
                }
            }
        }

        $pagesByLocale = [];
        foreach ($candidateNodes as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if ($rev->body instanceof PageBody) {
                    $pagesByLocale[$locale][strval($nodeId)] = $rev;
                }
            }
        }
        $locales = array_keys($pagesByLocale);
        sort($locales, SORT_STRING);
        foreach ($locales as $locale) {
            $pages = $pagesByLocale[$locale];
            $pageIds = array_map(strval(...), array_keys($pages));
            sort($pageIds, SORT_STRING);
            foreach ($pageIds as $nodeId) {
                /** @var PageBody $body */
                $body = $pages[$nodeId]->body;
                $path = $this->computePagePath($scope->locale, $locale, $nodeId, $pages, $contributions->documentAliases);
                RouteNormalizer::assertNotSystemPrefix($path, $reservedPrefixes);
                RouteNormalizer::assertNotReservedSubtree($path, $reservedSubtrees);
                RouteNormalizer::assertUnambiguousLocale($path, $locale, $scope->locale, $supportedLocales);
                $this->registerRouteEntry(new RouteEntry(
                    siteId: $scope->scope->scopeId,
                    locale: $locale,
                    normalizedPath: $path,
                    owner: 'cms.content',
                    target: $nodeId,
                    kind: 'canonical',
                    indexable: ! array_key_exists('index', $body->seo) || (bool) $body->seo['index'],
                    releaseNo: $releaseNo,
                ), $byExternalPath, $canonicalByTarget);
            }
        }

        foreach ($contributions->goneEntries as $gone) {
            $norm = RouteNormalizer::normalizeRequestPath($gone['path'])['normalized'];
            RouteNormalizer::assertNotSystemPrefix($norm, $reservedPrefixes);
            RouteNormalizer::assertUnambiguousLocale($norm, $gone['locale'], $scope->locale, $supportedLocales);
            if (isset($byExternalPath[$norm])) {
                throw new PublicationException('route_conflict', 409, "Gone path '{$norm}' conflicts with active route.", ['path' => $norm]);
            }
            $byExternalPath[$norm] = new RouteEntry($scope->scope->scopeId, $gone['locale'], $releaseNo, $norm, $gone['owner'], $gone['target'], 'gone', false);
        }

        foreach ($contributions->previousRoutes as $prev) {
            if (! isset($updatedOwners[$prev->owner])) {
                continue;
            }
            if ($prev->kind === 'gone') {
                if (isset($byExternalPath[$prev->normalizedPath])) {
                    $existing = $byExternalPath[$prev->normalizedPath];
                    if ($existing->owner !== $prev->owner || $existing->target !== $prev->target || $existing->locale !== $prev->locale) {
                        throw new PublicationException('previous_route_conflict', 409, "Previous gone path '{$prev->normalizedPath}' cannot be silently reassigned from {$prev->owner}:{$prev->target} to {$existing->owner}:{$existing->target}.", ['path' => $prev->normalizedPath]);
                    }

                    continue;
                }
                $byExternalPath[$prev->normalizedPath] = new RouteEntry($scope->scope->scopeId, $prev->locale, $releaseNo, $prev->normalizedPath, $prev->owner, $prev->target, 'gone', false);

                continue;
            }

            $currentCanonical = $canonicalByTarget["{$prev->locale}|{$prev->owner}|{$prev->target}"] ?? null;
            if ($currentCanonical === null || $prev->normalizedPath === $currentCanonical->normalizedPath) {
                continue;
            }

            if (isset($byExternalPath[$prev->normalizedPath])) {
                $existing = $byExternalPath[$prev->normalizedPath];
                if ($existing->owner === $prev->owner && $existing->target === $prev->target && $existing->locale === $prev->locale) {
                    continue;
                }
                $homePath = $prev->locale === $scope->locale ? '/' : '/'.$prev->locale;
                if ($prev->normalizedPath === $homePath && $prev->owner === 'cms.content' && $existing->owner === 'cms.content' && $prev->kind === 'canonical' && $existing->kind === 'canonical' && $existing->locale === $prev->locale) {
                    continue;
                }
                throw new PublicationException('previous_route_conflict', 409, "Previous path '{$prev->normalizedPath}' of {$prev->owner}:{$prev->target} ({$prev->locale}) collides with {$existing->owner}:{$existing->target} ({$existing->locale}).", ['path' => $prev->normalizedPath, 'previousOwner' => $prev->owner, 'previousTarget' => $prev->target, 'newOwner' => $existing->owner, 'newTarget' => $existing->target]);
            }

            RouteNormalizer::assertUnambiguousLocale($prev->normalizedPath, $prev->locale, $scope->locale, $supportedLocales);
            $byExternalPath[$prev->normalizedPath] = new RouteEntry($scope->scope->scopeId, $prev->locale, $releaseNo, $prev->normalizedPath, $prev->owner, $prev->target, 'redirect', false);
        }

        $redirectPairs = [];
        foreach ($byExternalPath as $entry) {
            RouteNormalizer::assertUnambiguousLocale($entry->normalizedPath, $entry->locale, $scope->locale, $supportedLocales);
            if ($entry->kind === 'redirect') {
                $targetKey = "{$entry->locale}|{$entry->owner}|{$entry->target}";
                $canonical = $canonicalByTarget[$targetKey] ?? null;
                if ($canonical === null) {
                    throw new PublicationException('missing_canonical', 422, "Redirect '{$entry->normalizedPath}' has no canonical target for {$targetKey}.", ['path' => $entry->normalizedPath, 'target' => $entry->target]);
                }
                if ($canonical->normalizedPath === $entry->normalizedPath) {
                    throw new PublicationException('redirect_cycle', 409, "Redirect '{$entry->normalizedPath}' loops onto itself.", ['path' => $entry->normalizedPath]);
                }
                $redirectPairs[$entry->normalizedPath] = $canonical->normalizedPath;
            }
        }
        $this->assertNoRedirectCycles($redirectPairs);

        $entries = array_values($byExternalPath);
        usort($entries, static function (RouteEntry $a, RouteEntry $b): int {
            $cmp = strcmp($a->locale, $b->locale);

            return $cmp !== 0 ? $cmp : strcmp($a->normalizedPath, $b->normalizedPath);
        });

        $externalPathToLocale = [];
        $sitemap = [];
        $domain = rtrim(strtolower($contributions->canonicalDomain), '/');
        foreach ($entries as $entry) {
            $externalPathToLocale[$entry->normalizedPath] = $entry->locale;
            if ($entry->kind === 'canonical' && $entry->indexable) {
                $sitemap[] = [
                    'path' => $entry->normalizedPath,
                    'canonicalUrl' => 'https://'.$domain.RouteNormalizer::encodeCanonicalPath($entry->normalizedPath),
                    'locale' => $entry->locale,
                    'owner' => $entry->owner,
                    'target' => $entry->target,
                ];
            }
        }

        return new RouteMap(
            entries: $entries,
            externalPathToLocale: $externalPathToLocale,
            canonicalDomain: $domain,
            domainAliases: array_values(array_unique(array_map(strtolower(...), $contributions->domainAliases))),
            reservedSubtrees: $reservedSubtrees,
            sitemap: $sitemap,
            routesHash: CanonicalJson::hash(array_map(static fn (RouteEntry $e): array => $e->toArray(), $entries)),
        );
    }

    /** @param array<string, array{slug: string, parentId: ?string, seo: array<string, mixed>}> $pages */
    private function computeDocumentPagePath(string $defaultLocale, string $locale, string $docId, array $pages): string
    {
        $segments = [];
        $visited = [];
        $cursor = $docId;
        while ($cursor !== null) {
            if (isset($visited[$cursor])) {
                throw new PublicationException('page_cycle', 422, "Cycle detected in page parent chain at '{$cursor}'.");
            }
            $visited[$cursor] = true;
            $meta = $pages[$cursor] ?? null;
            if ($meta === null) {
                throw new PublicationException('dangling_parent', 422, "Missing page '{$cursor}' while building path.");
            }
            if ($meta['slug'] === 'home' && $meta['parentId'] === null) {
                break;
            }
            $segments[] = RouteNormalizer::normalizeCmsSegment($meta['slug']);
            $cursor = $meta['parentId'];
        }
        $segments = array_reverse($segments);
        if ($locale !== $defaultLocale) {
            array_unshift($segments, RouteNormalizer::normalizeCmsSegment($locale));
        }
        $path = $segments === [] ? '/' : '/'.implode('/', $segments);
        if (strlen($path) > self::MAX_PATH_BYTES) {
            throw new PublicationException('path_too_long', 422, "Page '{$docId}' path exceeds 1536 bytes.");
        }

        return $path;
    }

    /**
     * @param  array<string, Revision>  $pages
     * @param  array<string, string>  $aliases
     */
    private function computePagePath(string $defaultLocale, string $locale, string $nodeId, array $pages, array $aliases = []): string
    {
        $segments = [];
        $visited = [];
        $cursor = $aliases[$nodeId] ?? $aliases[strtolower($nodeId)] ?? $nodeId;
        while ($cursor !== null) {
            if (isset($visited[$cursor])) {
                throw new PublicationException('page_cycle', 422, "Cycle detected in page parent chain at '{$cursor}'.");
            }
            $visited[$cursor] = true;
            $rev = $pages[$cursor] ?? null;
            if ($rev === null || ! $rev->body instanceof PageBody) {
                throw new PublicationException('dangling_parent', 422, "Missing page '{$cursor}' while building path.");
            }
            if ($rev->body->slug === 'home' && $rev->body->parentId === null) {
                break;
            }
            $segments[] = RouteNormalizer::normalizeCmsSegment($rev->body->slug);
            $parentId = $rev->body->parentId;
            $cursor = $parentId !== null ? ($aliases[$parentId] ?? $aliases[strtolower($parentId)] ?? $parentId) : null;
        }
        $segments = array_reverse($segments);
        if ($locale !== $defaultLocale) {
            array_unshift($segments, RouteNormalizer::normalizeCmsSegment($locale));
        }
        $path = $segments === [] ? '/' : '/'.implode('/', $segments);
        if (strlen($path) > self::MAX_PATH_BYTES) {
            throw new PublicationException('path_too_long', 422, "Page '{$nodeId}' path exceeds 1536 bytes.");
        }

        return $path;
    }

    /**
     * @param  array<string, RouteEntry>  $byExternalPath
     * @param  array<string, RouteEntry>  $canonicalByTarget
     */
    private function registerRouteEntry(RouteEntry $entry, array &$byExternalPath, array &$canonicalByTarget): void
    {
        if (isset($byExternalPath[$entry->normalizedPath])) {
            $existing = $byExternalPath[$entry->normalizedPath];
            throw new PublicationException(
                $existing->locale !== $entry->locale ? 'cross_locale_path_conflict' : 'route_conflict',
                409,
                "Path '{$entry->normalizedPath}' already claimed by {$existing->owner}:{$existing->target} ({$existing->locale}).",
                ['path' => $entry->normalizedPath, 'existingOwner' => $existing->owner, 'existingTarget' => $existing->target, 'existingLocale' => $existing->locale, 'newOwner' => $entry->owner, 'newTarget' => $entry->target, 'newLocale' => $entry->locale],
            );
        }
        if ($entry->kind === 'canonical') {
            $targetKey = "{$entry->locale}|{$entry->owner}|{$entry->target}";
            if (isset($canonicalByTarget[$targetKey])) {
                throw new PublicationException('duplicate_canonical_target', 409, "Duplicate canonical route for {$targetKey}.", ['target' => $entry->target, 'owner' => $entry->owner, 'locale' => $entry->locale]);
            }
            $canonicalByTarget[$targetKey] = $entry;
        }
        $byExternalPath[$entry->normalizedPath] = $entry;
    }

    /** @param array<string, string> $edges */
    private function assertNoRedirectCycles(array $edges): void
    {
        foreach (array_keys($edges) as $start) {
            $visited = [$start => true];
            $cursor = $edges[$start];
            while ($cursor !== null) {
                if (isset($visited[$cursor])) {
                    throw new PublicationException('redirect_cycle', 409, "Redirect cycle detected involving '{$cursor}'.", ['cycleAt' => $cursor]);
                }
                $visited[$cursor] = true;
                $cursor = $edges[$cursor] ?? null;
            }
        }
    }
}
