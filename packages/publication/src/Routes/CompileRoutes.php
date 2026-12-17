<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Routes;

use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Sites\SiteScope;
use Illuminate\Routing\Router;
use Normalizer;

/**
 * Compiles and validates the complete URL route map for a publication generation (C4 / J4):
 * - Reserves system prefixes (including mounted Laravel routes like pages/{slug}) & catalog subtrees BEFORE CMS pages (T11-R1-12).
 * - Preserves untouched external route owners & reserved subtrees across sibling publishes and diagnoses collisions (T11-R1-11).
 * - Single-decode segment validation + UTF-8 + NFC normalization via ext-intl.
 * - Unambiguous reverse locale verification on every external path (T11-R1-12).
 * - Strict Catalog UrlRoutes verification confirming exact target, canonical slug, and known slugs (T11-R1-10).
 * - Single-hop redirect shortening, reverse-alias cleanup (removing old redirect arc), and cycle rejection.
 * - Sitemap generation containing ONLY active indexable canonical routes (never gone/redirects).
 */
final class CompileRoutes
{
    public const int MAX_PATH_BYTES = 1536;

    /** @var list<string> */
    public const array SYSTEM_PREFIXES = [
        'admin',
        'api',
        'auth',
        'preview',
        'media',
        'assets',
        'pages',
        'public-page',
        'robots.txt',
        'sitemap.xml',
    ];

    /**
     * Collects all reserved system prefixes including mounted static Laravel route prefixes (T11-R1-12).
     *
     * @param list<string> $extraPrefixes
     * @return list<string>
     */
    public static function collectReservedPrefixes(array $extraPrefixes = []): array
    {
        $prefixes = [...self::SYSTEM_PREFIXES, ...$extraPrefixes];

        if (function_exists('app') && app()->bound('router')) {
            $router = app('router');
            if ($router instanceof Router) {
                foreach ($router->getRoutes()->getRoutes() as $route) {
                    if ($route->isFallback) {
                        continue;
                    }
                    $uri = trim($route->uri(), '/');
                    if ($uri === '' || str_starts_with($uri, '{')) {
                        continue;
                    }
                    $first = strtolower(explode('/', $uri, 2)[0]);
                    if ($first !== '' && !str_contains($first, '{')) {
                        $prefixes[] = $first;
                    }
                }
            }
        }

        return array_values(array_unique(array_map(
            static fn (string $p): string => trim(strtolower($p), '/'),
            $prefixes,
        )));
    }

    /**
     * Normalizes an incoming raw HTTP path (without query) according to C4 rules.
     *
     * @return array{normalized: string, redirectNeeded: bool, rawPath: string}
     */
    public static function normalizeRequestPath(string $rawUri): array
    {
        $qPos = strpos($rawUri, '?');
        $rawPath = $qPos !== false ? substr($rawUri, 0, $qPos) : $rawUri;

        if ($rawPath === '') {
            $rawPath = '/';
        }
        if ($rawPath[0] !== '/') {
            throw new PublicationException('invalid_path', 400, 'Path must start with /.');
        }

        if (str_contains($rawPath, '\\') || str_contains($rawPath, "\0") || preg_match('/[\x00-\x1f\x7f]/', $rawPath) === 1) {
            throw new PublicationException('invalid_path_control', 400, 'Control character or backslash in path.');
        }

        if (preg_match('/%25(?:2f|5c|00)/i', $rawPath) === 1) {
            throw new PublicationException('double_encoded_separator', 400, 'Double-encoded path separator rejected.');
        }

        if (preg_match('/%(?:2f|5c|00)/i', $rawPath) === 1) {
            throw new PublicationException('encoded_separator', 400, 'Encoded path separator rejected.');
        }

        if (preg_match('/%(?![0-9a-fA-F]{2})/', $rawPath) === 1) {
            throw new PublicationException('invalid_percent_encoding', 400, 'Malformed percent encoding.');
        }

        if ($rawPath === '/') {
            return ['normalized' => '/', 'redirectNeeded' => false, 'rawPath' => '/'];
        }

        $hadTrailingSlash = str_ends_with($rawPath, '/');
        $trimmed = $hadTrailingSlash ? substr($rawPath, 0, -1) : $rawPath;

        if ($trimmed === '' || str_contains($trimmed, '//')) {
            throw new PublicationException('empty_path_segment', 400, 'Empty internal path segment rejected.');
        }

        $rawSegments = explode('/', ltrim($trimmed, '/'));
        $normalizedSegments = [];
        $nfcChanged = false;

        foreach ($rawSegments as $rawSeg) {
            if ($rawSeg === '') {
                throw new PublicationException('empty_path_segment', 400, 'Empty internal path segment rejected.');
            }

            $decoded = rawurldecode($rawSeg);

            if (!mb_check_encoding($decoded, 'UTF-8')) {
                throw new PublicationException('invalid_utf8', 400, 'Invalid UTF-8 sequence in path segment.');
            }
            if (str_contains($decoded, '/') || str_contains($decoded, '\\') || str_contains($decoded, "\0") || preg_match('/[\x00-\x1f\x7f]/', $decoded) === 1) {
                throw new PublicationException('encoded_separator', 400, 'Decoded segment contains forbidden separator or control char.');
            }
            if ($decoded === '.' || $decoded === '..') {
                throw new PublicationException('dot_segment_forbidden', 400, 'Dot segment rejected.');
            }

            $nfc = Normalizer::normalize($decoded, Normalizer::FORM_C);
            if (!is_string($nfc) || $nfc === '') {
                throw new PublicationException('nfc_normalization_failed', 400, 'NFC normalization failed.');
            }
            if ($nfc !== $decoded) {
                $nfcChanged = true;
            }

            $normalizedSegments[] = $nfc;
        }

        $normalized = '/'.implode('/', $normalizedSegments);
        if (strlen($normalized) > self::MAX_PATH_BYTES) {
            throw new PublicationException('path_too_long', 422, 'Normalized path exceeds 1536 bytes B-tree limit.');
        }

        return [
            'normalized' => $normalized,
            'redirectNeeded' => $hadTrailingSlash || $nfcChanged,
            'rawPath' => $rawPath,
        ];
    }

    /**
     * Validates a CMS segment (letters, numbers, hyphen; case preserved; NFC).
     */
    public static function normalizeCmsSegment(string $segment): string
    {
        if ($segment === '') {
            throw new PublicationException('invalid_cms_segment', 422, 'CMS segment cannot be empty.');
        }
        if (!mb_check_encoding($segment, 'UTF-8')) {
            throw new PublicationException('invalid_utf8', 422, 'Invalid UTF-8 in CMS slug.');
        }
        $nfc = Normalizer::normalize($segment, Normalizer::FORM_C);
        if (!is_string($nfc) || $nfc === '') {
            throw new PublicationException('nfc_normalization_failed', 422, 'NFC normalization failed.');
        }
        if (preg_match('/\A[\p{L}\p{N}-]+\z/u', $nfc) !== 1) {
            throw new PublicationException('invalid_cms_segment', 422, "Invalid CMS segment '{$segment}'.");
        }

        return $nfc;
    }

    /**
     * Encodes a normalized NFC path segment-by-segment for canonical Location / HTML URLs.
     */
    public static function encodeCanonicalPath(string $normalizedPath): string
    {
        if ($normalizedPath === '/') {
            return '/';
        }
        $segments = explode('/', ltrim($normalizedPath, '/'));

        return '/'.implode('/', array_map(static fn (string $s): string => rawurlencode($s), $segments));
    }

    /**
     * Resolves locale from external path BEFORE DB lookup (C4: default site locale has no prefix,
     * secondary locales carry immutable /{locale}/... prefix).
     *
     * @param list<string> $supportedLocales
     */
    public static function detectLocale(string $normalizedPath, string $defaultLocale, array $supportedLocales = ['ru', 'en']): string
    {
        if ($normalizedPath === '/') {
            return $defaultLocale;
        }
        $parts = explode('/', ltrim($normalizedPath, '/'));
        $first = $parts[0] ?? '';
        if ($first !== '' && $first !== $defaultLocale && in_array($first, $supportedLocales, true)) {
            return $first;
        }

        return $defaultLocale;
    }

    /**
     * Compiles the full route table for a candidate generation.
     *
     * @param array<string, array<string, Revision>> $candidateNodes nodeId => locale => Revision
     */
    public function handle(
        SiteScope $scope,
        array $candidateNodes,
        RouteContributions $contributions,
    ): RouteMap {
        $generation = $contributions->generation;
        $supportedLocales = array_values(array_unique([$scope->locale, ...$contributions->supportedLocales]));
        $reservedPrefixes = self::collectReservedPrefixes($contributions->reservedPrefixes);

        // Preserve previously reserved subtrees unless explicitly released (T11-R1-11).
        $rawSubtrees = $contributions->releaseReservedSubtrees
            ? $contributions->reservedSubtrees
            : [...$contributions->previousReservedSubtrees, ...$contributions->reservedSubtrees];
        $reservedSubtrees = [];
        foreach ($rawSubtrees as $sub) {
            $norm = self::normalizeRequestPath($sub)['normalized'];
            $reservedSubtrees[] = $norm;
        }
        $reservedSubtrees = array_values(array_unique($reservedSubtrees));
        sort($reservedSubtrees, SORT_STRING);

        // Determine which route owners are being updated in this ChangeSet (T11-R1-11).
        $updatedOwners = ['cms.content' => true];
        foreach ($contributions->replacedRouteOwners as $owner) {
            $updatedOwners[$owner] = true;
        }
        foreach ($contributions->entries as $contrib) {
            $updatedOwners[$contrib->owner] = true;
        }

        /** @var array<string, RouteEntry> $byExternalPath normalizedPath => RouteEntry */
        $byExternalPath = [];
        /** @var array<string, RouteEntry> $canonicalByTarget "{locale}|{owner}|{target}" => RouteEntry */
        $canonicalByTarget = [];
        /** @var array<string, string> $explicitRedirectGraph fromPath => toPath */
        $explicitRedirectGraph = [];

        // 0. Preserve untouched external owners from active head verbatim (T11-R1-11)!
        foreach ($contributions->previousRoutes as $prev) {
            if (isset($updatedOwners[$prev->owner])) {
                continue;
            }
            $this->assertNotSystemPrefix($prev->normalizedPath, $reservedPrefixes);
            $this->assertUnambiguousLocale($prev->normalizedPath, $prev->locale, $scope->locale, $supportedLocales);
            $preserved = new RouteEntry(
                siteId: $scope->siteId,
                locale: $prev->locale,
                generation: $generation,
                normalizedPath: $prev->normalizedPath,
                owner: $prev->owner,
                target: $prev->target,
                kind: $prev->kind,
                indexable: $prev->kind === 'canonical' && $prev->indexable,
            );
            $this->registerRouteEntry($preserved, $byExternalPath, $canonicalByTarget);
        }

        // 1. Process explicit non-CMS contributions FIRST, verifying redirect cycles and catalog contributions (T11-R1-10).
        $catalogEntriesByEntity = [];
        $nonCatalogContribs = [];
        foreach ($contributions->entries as $contrib) {
            $norm = self::normalizeRequestPath($contrib->path);
            if ($norm['redirectNeeded']) {
                throw new PublicationException(
                    'non_canonical_contribution_path',
                    422,
                    "Route contribution path '{$contrib->path}' must already be NFC and without trailing slash.",
                );
            }
            $path = $norm['normalized'];
            $this->assertNotSystemPrefix($path, $reservedPrefixes);

            if ($contrib->kind === 'redirect' && $contrib->redirectToPath !== null) {
                $targetPath = self::normalizeRequestPath($contrib->redirectToPath)['normalized'];
                $explicitRedirectGraph[$path] = $targetPath;
            }

            $isCatalogEntity = $contrib->owner === 'store.catalog'
                && ($contrib->entityId !== null || $contrib->entityType !== null);

            if ($isCatalogEntity) {
                if ($contrib->entityId === null || $contrib->entityId === '' || $contrib->entityType === null || $contrib->entityType === '') {
                    throw new PublicationException(
                        'catalog_entity_missing',
                        422,
                        "Catalog route '{$path}' requires explicit entityType and entityId.",
                    );
                }
                if ($contrib->target !== $contrib->entityId) {
                    throw new PublicationException(
                        'catalog_target_mismatch',
                        409,
                        "Catalog route '{$path}' target '{$contrib->target}' does not match entityId '{$contrib->entityId}'.",
                        ['path' => $path, 'target' => $contrib->target, 'entityId' => $contrib->entityId],
                    );
                }
                $catalogEntriesByEntity["{$contrib->locale}|{$contrib->entityType}|{$contrib->entityId}"][] = [
                    'path' => $path,
                    'contrib' => $contrib,
                ];
            } else {
                $nonCatalogContribs[] = ['path' => $path, 'contrib' => $contrib];
            }
        }

        // Verify explicit redirect graph for cycles BEFORE adapter/entity checks!
        $this->assertNoRedirectCycles($explicitRedirectGraph);

        foreach ($nonCatalogContribs as $item) {
            /** @var RouteContribution $contrib */
            $contrib = $item['contrib'];
            $entry = new RouteEntry(
                siteId: $scope->siteId,
                locale: $contrib->locale,
                generation: $generation,
                normalizedPath: $item['path'],
                owner: $contrib->owner,
                target: $contrib->target,
                kind: $contrib->kind,
                indexable: $contrib->kind === 'canonical' && $contrib->indexable,
            );
            $this->registerRouteEntry($entry, $byExternalPath, $canonicalByTarget);
        }

        // Verify EVERY catalog contribution against CatalogRouteAdapter and derive RouteEntry::target from verified owner identity (T11-R1-10).
        if ($catalogEntriesByEntity !== []) {
            if ($contributions->catalogAdapter === null) {
                throw new PublicationException(
                    'catalog_adapter_unavailable',
                    503,
                    'CatalogRouteAdapter is required to verify store.catalog route contributions.',
                );
            }

            foreach ($catalogEntriesByEntity as $groupKey => $items) {
                [$locale, $entityType, $entityId] = explode('|', $groupKey, 3);
                $verifiedTarget = $this->verifyCatalogEntityGroup(
                    scope: $scope,
                    adapter: $contributions->catalogAdapter,
                    locale: $locale,
                    entityType: $entityType,
                    entityId: $entityId,
                    items: $items,
                    reservedSubtrees: $reservedSubtrees,
                );

                foreach ($items as $item) {
                    /** @var RouteContribution $c */
                    $c = $item['contrib'];
                    $entry = new RouteEntry(
                        siteId: $scope->siteId,
                        locale: $c->locale,
                        generation: $generation,
                        normalizedPath: $item['path'],
                        owner: $c->owner,
                        target: $verifiedTarget,
                        kind: $c->kind,
                        indexable: $c->kind === 'canonical' && $c->indexable,
                    );
                    $this->registerRouteEntry($entry, $byExternalPath, $canonicalByTarget);
                }
            }
        }

        // 2. Compile CMS page routes from candidate page revisions.
        $pagesByLocale = [];
        foreach ($candidateNodes as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if ($rev->body instanceof PageBody) {
                    $pagesByLocale[$locale][$nodeId] = $rev;
                }
            }
        }

        $locales = array_keys($pagesByLocale);
        sort($locales, SORT_STRING);
        foreach ($locales as $locale) {
            $pages = $pagesByLocale[$locale];
            $pageIds = array_keys($pages);
            sort($pageIds, SORT_STRING);

            foreach ($pageIds as $nodeId) {
                $rev = $pages[$nodeId];
                /** @var PageBody $body */
                $body = $rev->body;
                $path = $this->computePagePath($scope->locale, $locale, $nodeId, $pages);

                $this->assertNotSystemPrefix($path, $reservedPrefixes);
                $this->assertNotReservedSubtree($path, $reservedSubtrees);
                $this->assertUnambiguousLocale($path, $locale, $scope->locale, $supportedLocales);

                $indexable = !array_key_exists('index', $body->seo) || (bool) $body->seo['index'];
                $entry = new RouteEntry(
                    siteId: $scope->siteId,
                    locale: $locale,
                    generation: $generation,
                    normalizedPath: $path,
                    owner: 'cms.content',
                    target: $nodeId,
                    kind: 'canonical',
                    indexable: $indexable,
                );

                $this->registerRouteEntry($entry, $byExternalPath, $canonicalByTarget);
            }
        }

        // 3. Process explicit 410 gone entries (never indexable, never in sitemap).
        foreach ($contributions->goneEntries as $gone) {
            $norm = self::normalizeRequestPath($gone['path'])['normalized'];
            $this->assertNotSystemPrefix($norm, $reservedPrefixes);
            $this->assertUnambiguousLocale($norm, $gone['locale'], $scope->locale, $supportedLocales);
            if (isset($byExternalPath[$norm])) {
                throw new PublicationException(
                    'route_conflict',
                    409,
                    "Gone path '{$norm}' conflicts with active route.",
                    ['path' => $norm],
                );
            }
            $byExternalPath[$norm] = new RouteEntry(
                siteId: $scope->siteId,
                locale: $gone['locale'],
                generation: $generation,
                normalizedPath: $norm,
                owner: $gone['owner'],
                target: $gone['target'],
                kind: 'gone',
                indexable: false,
            );
        }

        // 4. Carry forward / shorten redirects from previous generation for updated owners,
        // removing old redirect arcs restored as canonical (ReverseAlias!) and diagnosing
        // takeover collisions when another target/owner claims a previous route (T11-R1-11).
        foreach ($contributions->previousRoutes as $prev) {
            if (!isset($updatedOwners[$prev->owner])) {
                // Untouched owner was already preserved intact in Step 0.
                continue;
            }

            if ($prev->kind === 'gone') {
                if (isset($byExternalPath[$prev->normalizedPath])) {
                    $existing = $byExternalPath[$prev->normalizedPath];
                    if ($existing->owner !== $prev->owner || $existing->target !== $prev->target || $existing->locale !== $prev->locale) {
                        throw new PublicationException(
                            'previous_route_conflict',
                            409,
                            "Previous gone path '{$prev->normalizedPath}' cannot be silently reassigned from {$prev->owner}:{$prev->target} to {$existing->owner}:{$existing->target}.",
                            ['path' => $prev->normalizedPath],
                        );
                    }
                    continue;
                }
                $byExternalPath[$prev->normalizedPath] = new RouteEntry(
                    siteId: $scope->siteId,
                    locale: $prev->locale,
                    generation: $generation,
                    normalizedPath: $prev->normalizedPath,
                    owner: $prev->owner,
                    target: $prev->target,
                    kind: 'gone',
                    indexable: false,
                );
                continue;
            }

            $targetKey = "{$prev->locale}|{$prev->owner}|{$prev->target}";
            $currentCanonical = $canonicalByTarget[$targetKey] ?? null;
            if ($currentCanonical === null) {
                continue;
            }

            if ($prev->normalizedPath === $currentCanonical->normalizedPath) {
                // ReverseAlias: previous redirect (or canonical) path is NOW the canonical path again!
                continue;
            }

            if (isset($byExternalPath[$prev->normalizedPath])) {
                $existing = $byExternalPath[$prev->normalizedPath];
                if ($existing->owner === $prev->owner && $existing->target === $prev->target && $existing->locale === $prev->locale) {
                    // Explicit route for the exact same entity already contributed.
                    continue;
                }
                // The locale home is a role transferred by the complete revision set.
                // Its old canonical must not become a redirect over the new home.
                $homePath = $prev->locale === $scope->locale ? '/' : '/'.$prev->locale;
                if ($prev->normalizedPath === $homePath
                    && $prev->owner === 'cms.content' && $existing->owner === 'cms.content'
                    && $prev->kind === 'canonical' && $existing->kind === 'canonical'
                    && $existing->locale === $prev->locale) {
                    continue;
                }
                throw new PublicationException(
                    'previous_route_conflict',
                    409,
                    "Previous path '{$prev->normalizedPath}' of {$prev->owner}:{$prev->target} ({$prev->locale}) collides with {$existing->owner}:{$existing->target} ({$existing->locale}).",
                    [
                        'path' => $prev->normalizedPath,
                        'previousOwner' => $prev->owner,
                        'previousTarget' => $prev->target,
                        'newOwner' => $existing->owner,
                        'newTarget' => $existing->target,
                    ],
                );
            }

            // Shorten directly to current canonical target (single-hop 301!).
            $this->assertUnambiguousLocale($prev->normalizedPath, $prev->locale, $scope->locale, $supportedLocales);
            $byExternalPath[$prev->normalizedPath] = new RouteEntry(
                siteId: $scope->siteId,
                locale: $prev->locale,
                generation: $generation,
                normalizedPath: $prev->normalizedPath,
                owner: $prev->owner,
                target: $prev->target,
                kind: 'redirect',
                indexable: false,
            );
        }

        // 5. Final integrity verification over the complete compiled route set.
        $redirectPairs = [];
        foreach ($byExternalPath as $entry) {
            $this->assertUnambiguousLocale($entry->normalizedPath, $entry->locale, $scope->locale, $supportedLocales);
            if ($entry->kind === 'redirect') {
                $targetKey = "{$entry->locale}|{$entry->owner}|{$entry->target}";
                $canonical = $canonicalByTarget[$targetKey] ?? null;
                if ($canonical === null) {
                    throw new PublicationException(
                        'missing_canonical',
                        422,
                        "Redirect '{$entry->normalizedPath}' has no canonical target for {$targetKey}.",
                        ['path' => $entry->normalizedPath, 'target' => $entry->target],
                    );
                }
                if ($canonical->normalizedPath === $entry->normalizedPath) {
                    throw new PublicationException(
                        'redirect_cycle',
                        409,
                        "Redirect '{$entry->normalizedPath}' loops onto itself.",
                        ['path' => $entry->normalizedPath],
                    );
                }
                $redirectPairs[$entry->normalizedPath] = $canonical->normalizedPath;
            }
        }
        $this->assertNoRedirectCycles($redirectPairs);

        $entries = array_values($byExternalPath);
        usort($entries, static fn (RouteEntry $a, RouteEntry $b): int => strcmp($a->locale, $b->locale)
            ?: strcmp($a->normalizedPath, $b->normalizedPath));

        $externalPathToLocale = [];
        $sitemap = [];
        $domain = rtrim(strtolower($contributions->canonicalDomain), '/');

        foreach ($entries as $entry) {
            $externalPathToLocale[$entry->normalizedPath] = $entry->locale;
            if ($entry->kind === 'canonical' && $entry->indexable) {
                $sitemap[] = [
                    'path' => $entry->normalizedPath,
                    'canonicalUrl' => 'https://'.$domain.self::encodeCanonicalPath($entry->normalizedPath),
                    'locale' => $entry->locale,
                    'owner' => $entry->owner,
                    'target' => $entry->target,
                ];
            }
        }

        $routesHash = CanonicalJson::hash(array_map(static fn (RouteEntry $e): array => $e->toArray(), $entries));

        return new RouteMap(
            entries: $entries,
            externalPathToLocale: $externalPathToLocale,
            canonicalDomain: $domain,
            domainAliases: array_values(array_unique(array_map('strtolower', $contributions->domainAliases))),
            reservedSubtrees: $reservedSubtrees,
            sitemap: $sitemap,
            routesHash: $routesHash,
        );
    }

    /**
     * Re-verifies all store.catalog routes against the CatalogRouteAdapter right before CAS commit (T11-R1-10).
     *
     * @param list<RouteEntry> $entries
     * @param array<string, array{entityType: string, entityId: string, locale: string, canonicalSlug: string}> $catalogVerifications
     * @param list<string> $reservedSubtrees
     */
    public static function reverifyCatalogBeforeCommit(
        SiteScope $scope,
        array $entries,
        array $catalogVerifications,
        CatalogRouteAdapter $adapter,
        array $reservedSubtrees = [],
    ): void {
        $catalogEntries = array_values(array_filter(
            $entries,
            static fn (RouteEntry $e): bool => $e->owner === 'store.catalog' && $e->kind !== 'gone',
        ));
        if ($catalogEntries === []) {
            return;
        }

        // Only re-verify catalog entity routes (mount roots like 'catalog-root' have no catalog entity record).
        $metaByLocaleTarget = [];
        foreach ($catalogVerifications as $v) {
            $metaByLocaleTarget["{$v['locale']}|{$v['entityId']}"] = $v;
        }

        $grouped = [];
        foreach ($catalogEntries as $entry) {
            $meta = $metaByLocaleTarget["{$entry->locale}|{$entry->target}"] ?? null;
            if ($meta === null && !\Illuminate\Support\Str::isUuid($entry->target)) {
                continue;
            }
            $entityType = $meta['entityType'] ?? 'product';
            $grouped["{$entry->locale}|{$entityType}|{$entry->target}"][] = [
                'path' => $entry->normalizedPath,
                'kind' => $entry->kind,
                'target' => $entry->target,
                'expectedCanonicalSlug' => $meta['canonicalSlug'] ?? null,
            ];
        }

        foreach ($grouped as $groupKey => $items) {
            [$locale, $entityType, $entityId] = explode('|', $groupKey, 3);
            $adapterCanonical = $adapter->findCanonical($scope, $entityType, $entityId, $locale);
            if ($adapterCanonical === null || $adapterCanonical['entityId'] !== $entityId) {
                throw new PublicationException(
                    'catalog_changed',
                    409,
                    "Catalog canonical changed before commit for {$entityType}:{$entityId} ({$locale}).",
                );
            }
            $expectedCanonSlug = $items[0]['expectedCanonicalSlug'] ?? null;
            if ($expectedCanonSlug !== null && $adapterCanonical['slug'] !== $expectedCanonSlug) {
                throw new PublicationException(
                    'catalog_changed',
                    409,
                    "Catalog canonical slug changed from '{$expectedCanonSlug}' to '{$adapterCanonical['slug']}' before commit.",
                );
            }

            $knownSlugs = [];
            foreach ($adapter->forEntity($scope, $entityType, $entityId, $locale) as $row) {
                if ($row['entityId'] !== $entityId) {
                    throw new PublicationException('catalog_entity_mismatch', 409, "Catalog forEntity mismatch for '{$entityId}'.");
                }
                $knownSlugs[$row['slug']] = (bool) $row['isCanonical'];
            }

            foreach ($items as $item) {
                $matched = self::matchAdapterSlug($scope, $adapter, $item['path'], $locale, $knownSlugs, $reservedSubtrees);
                if ($matched === null || $matched['resolved']['entityId'] !== $entityId) {
                    throw new PublicationException(
                        'catalog_changed',
                        409,
                        "Catalog route '{$item['path']}' failed pre-commit verification for '{$entityId}'.",
                    );
                }
                if ($item['kind'] === 'canonical' && ($matched['resolved']['kind'] !== 'canonical' || $matched['slug'] !== $adapterCanonical['slug'])) {
                    throw new PublicationException(
                        'catalog_changed',
                        409,
                        "Catalog canonical route '{$item['path']}' diverged before commit.",
                    );
                }
            }
        }
    }

    /**
     * Strictly verifies a group of catalog contributions for one entity against CatalogRouteAdapter (T11-R1-10).
     *
     * @param list<array{path: string, contrib: RouteContribution}> $items
     * @param list<string> $reservedSubtrees
     */
    private function verifyCatalogEntityGroup(
        SiteScope $scope,
        CatalogRouteAdapter $adapter,
        string $locale,
        string $entityType,
        string $entityId,
        array $items,
        array $reservedSubtrees,
    ): string {
        $adapterCanonical = $adapter->findCanonical($scope, $entityType, $entityId, $locale);
        if ($adapterCanonical === null) {
            throw new PublicationException(
                'catalog_canonical_missing',
                409,
                "Catalog adapter has no canonical route for {$entityType}:{$entityId} ({$locale}).",
            );
        }
        if ($adapterCanonical['entityId'] !== $entityId) {
            throw new PublicationException(
                'catalog_entity_mismatch',
                409,
                "Catalog canonical entity mismatch for {$entityId}.",
            );
        }

        $adapterAll = $adapter->forEntity($scope, $entityType, $entityId, $locale);
        $knownSlugs = [];
        foreach ($adapterAll as $row) {
            if ($row['entityId'] !== $entityId) {
                throw new PublicationException(
                    'catalog_entity_mismatch',
                    409,
                    "Catalog forEntity returned mismatched entityId '{$row['entityId']}' for '{$entityId}'.",
                );
            }
            $knownSlugs[(string) $row['slug']] = (bool) $row['isCanonical'];
        }

        $canonicalSlug = (string) $adapterCanonical['slug'];
        if (!array_key_exists($canonicalSlug, $knownSlugs) || $knownSlugs[$canonicalSlug] !== true) {
            throw new PublicationException(
                'catalog_canonical_mismatch',
                409,
                "Catalog canonical slug '{$canonicalSlug}' is not marked canonical in forEntity for '{$entityId}'.",
            );
        }

        $sawCanonical = false;
        foreach ($items as $item) {
            /** @var RouteContribution $c */
            $c = $item['contrib'];
            $path = $item['path'];

            if ($c->target !== $adapterCanonical['entityId']) {
                throw new PublicationException(
                    'catalog_target_mismatch',
                    409,
                    "Catalog route '{$path}' target '{$c->target}' does not match verified owner entityId '{$adapterCanonical['entityId']}'.",
                );
            }

            $matched = self::matchAdapterSlug($scope, $adapter, $path, $locale, $knownSlugs, $reservedSubtrees);
            if ($matched === null) {
                // Check whether the slug actually resolves to a different entityId before reporting unverified.
                foreach (self::extractSlugCandidates($path, $locale, $reservedSubtrees) as $candSlug) {
                    $probe = $adapter->resolve($scope, $candSlug, $locale);
                    if ($probe !== null && $probe['entityId'] !== $adapterCanonical['entityId']) {
                        throw new PublicationException(
                            'catalog_entity_mismatch',
                            409,
                            "Catalog resolve for '{$path}' returned entity '{$probe['entityId']}' instead of '{$adapterCanonical['entityId']}'.",
                        );
                    }
                }
                throw new PublicationException(
                    'catalog_route_unverified',
                    409,
                    "Catalog adapter could not verify '{$path}' against known slugs for entity '{$entityId}'.",
                    ['path' => $path, 'entityId' => $entityId],
                );
            }

            $resolved = $matched['resolved'];
            $matchedSlug = $matched['slug'];

            if ($resolved['entityId'] !== $adapterCanonical['entityId']) {
                throw new PublicationException(
                    'catalog_entity_mismatch',
                    409,
                    "Catalog resolve for '{$path}' returned entity '{$resolved['entityId']}' instead of '{$adapterCanonical['entityId']}'.",
                );
            }
            if ($resolved['canonicalSlug'] !== $canonicalSlug) {
                throw new PublicationException(
                    'catalog_canonical_mismatch',
                    409,
                    "Catalog resolve for '{$path}' points to '{$resolved['canonicalSlug']}' instead of canonical '{$canonicalSlug}'.",
                );
            }
            if ($c->kind === 'canonical') {
                if ($resolved['kind'] !== 'canonical' || $matchedSlug !== $canonicalSlug || $knownSlugs[$matchedSlug] !== true) {
                    throw new PublicationException(
                        'catalog_canonical_mismatch',
                        409,
                        "Catalog route '{$path}' declared canonical but does not match adapter canonical slug '{$canonicalSlug}'.",
                    );
                }
                $sawCanonical = true;
            } elseif ($c->kind === 'redirect') {
                if ($resolved['kind'] !== 'redirect' || $knownSlugs[$matchedSlug] !== false) {
                    throw new PublicationException(
                        'catalog_redirect_mismatch',
                        409,
                        "Catalog redirect '{$path}' is not a retired alias for entity '{$entityId}'.",
                    );
                }
            }
        }

        if (!$sawCanonical) {
            throw new PublicationException(
                'catalog_canonical_missing',
                409,
                "Catalog contributions for '{$entityId}' did not include its canonical route '{$canonicalSlug}'.",
            );
        }

        return (string) $adapterCanonical['entityId'];
    }

    /**
     * @param list<string> $reservedSubtrees
     * @return list<string>
     */
    private static function extractSlugCandidates(string $normalizedPath, string $locale, array $reservedSubtrees): array
    {
        $candidates = [];
        $fullNoSlash = ltrim($normalizedPath, '/');
        $candidates[] = $fullNoSlash;

        if (str_starts_with($fullNoSlash, $locale.'/')) {
            $candidates[] = substr($fullNoSlash, strlen($locale) + 1);
        }

        foreach ($reservedSubtrees as $sub) {
            $subPrefix = ltrim($sub, '/').'/';
            if (str_starts_with($fullNoSlash, $subPrefix)) {
                $candidates[] = substr($fullNoSlash, strlen($subPrefix));
            }
        }

        $parts = explode('/', $fullNoSlash);
        if (count($parts) > 1) {
            $candidates[] = (string) end($parts);
        }

        return array_values(array_unique(array_filter($candidates, static fn (string $s): bool => $s !== '')));
    }

    /**
     * Resolves a contributed catalog path against `$knownSlugs` and `$adapter->resolve()`.
     *
     * @param array<string, bool> $knownSlugs
     * @param list<string> $reservedSubtrees
     * @return ?array{slug: string, resolved: array{kind: string, slug: string, canonicalSlug: string, entityId: string}}
     */
    private static function matchAdapterSlug(
        SiteScope $scope,
        CatalogRouteAdapter $adapter,
        string $normalizedPath,
        string $locale,
        array $knownSlugs,
        array $reservedSubtrees,
    ): ?array {
        $candidates = self::extractSlugCandidates($normalizedPath, $locale, $reservedSubtrees);

        foreach ($candidates as $slug) {
            if (!array_key_exists($slug, $knownSlugs)) {
                continue;
            }
            $resolved = $adapter->resolve($scope, $slug, $locale);
            if ($resolved !== null) {
                return ['slug' => $slug, 'resolved' => $resolved];
            }
        }

        return null;
    }

    /**
     * Ensures every compiled external path resolves back to its exact declared locale (T11-R1-12).
     *
     * @param list<string> $supportedLocales
     */
    private function assertUnambiguousLocale(
        string $normalizedPath,
        string $entryLocale,
        string $defaultLocale,
        array $supportedLocales,
    ): void {
        $detected = self::detectLocale($normalizedPath, $defaultLocale, $supportedLocales);
        if ($detected !== $entryLocale) {
            throw new PublicationException(
                'ambiguous_locale_path',
                422,
                "Path '{$normalizedPath}' for locale '{$entryLocale}' resolves to locale '{$detected}' on read.",
                [
                    'path' => $normalizedPath,
                    'entryLocale' => $entryLocale,
                    'detectedLocale' => $detected,
                ],
            );
        }
    }

    /**
     * @param array<string, Revision> $pages
     */
    private function computePagePath(string $defaultLocale, string $locale, string $nodeId, array $pages): string
    {
        $segments = [];
        $visited = [];
        $cursor = $nodeId;
        while ($cursor !== null) {
            if (isset($visited[$cursor])) {
                throw new PublicationException('page_cycle', 422, "Cycle detected in page parent chain at '{$cursor}'.");
            }
            $visited[$cursor] = true;
            $rev = $pages[$cursor] ?? null;
            if ($rev === null || !$rev->body instanceof PageBody) {
                throw new PublicationException('dangling_parent', 422, "Missing page '{$cursor}' while building path.");
            }
            $slug = $rev->body->slug;
            if ($slug === 'home' && $rev->body->parentId === null) {
                $cursor = null;
                break;
            }
            $segments[] = self::normalizeCmsSegment($slug);
            $cursor = $rev->body->parentId;
        }
        $segments = array_reverse($segments);

        if ($locale !== $defaultLocale) {
            array_unshift($segments, self::normalizeCmsSegment($locale));
        }

        $path = $segments === [] ? '/' : '/'.implode('/', $segments);
        if (strlen($path) > self::MAX_PATH_BYTES) {
            throw new PublicationException('path_too_long', 422, "Page '{$nodeId}' path exceeds 1536 bytes.");
        }

        return $path;
    }

    /**
     * @param list<string> $reservedPrefixes
     */
    private function assertNotSystemPrefix(string $normalizedPath, array $reservedPrefixes): void
    {
        if ($normalizedPath === '/') {
            return;
        }
        $first = strtolower(explode('/', ltrim($normalizedPath, '/'))[0] ?? '');
        if (in_array($first, $reservedPrefixes, true)) {
            throw new PublicationException(
                'reserved_prefix_conflict',
                409,
                "Path '{$normalizedPath}' collides with reserved system prefix '/{$first}'.",
                ['path' => $normalizedPath, 'prefix' => $first],
            );
        }
    }

    /**
     * @param list<string> $reservedSubtrees
     */
    private function assertNotReservedSubtree(string $normalizedPath, array $reservedSubtrees): void
    {
        foreach ($reservedSubtrees as $subtree) {
            if ($normalizedPath === $subtree || str_starts_with($normalizedPath, $subtree.'/')) {
                throw new PublicationException(
                    'reserved_subtree_conflict',
                    409,
                    "CMS path '{$normalizedPath}' collides with reserved catalog subtree '{$subtree}'.",
                    ['path' => $normalizedPath, 'subtree' => $subtree],
                );
            }
        }
    }

    /**
     * @param array<string, RouteEntry> $byExternalPath
     * @param array<string, RouteEntry> $canonicalByTarget
     */
    private function registerRouteEntry(RouteEntry $entry, array &$byExternalPath, array &$canonicalByTarget): void
    {
        if (isset($byExternalPath[$entry->normalizedPath])) {
            $existing = $byExternalPath[$entry->normalizedPath];
            $code = $existing->locale !== $entry->locale ? 'cross_locale_path_conflict' : 'route_conflict';
            throw new PublicationException(
                $code,
                409,
                "Path '{$entry->normalizedPath}' already claimed by {$existing->owner}:{$existing->target} ({$existing->locale}).",
                [
                    'path' => $entry->normalizedPath,
                    'existingOwner' => $existing->owner,
                    'existingTarget' => $existing->target,
                    'existingLocale' => $existing->locale,
                    'newOwner' => $entry->owner,
                    'newTarget' => $entry->target,
                    'newLocale' => $entry->locale,
                ],
            );
        }

        if ($entry->kind === 'canonical') {
            $targetKey = "{$entry->locale}|{$entry->owner}|{$entry->target}";
            if (isset($canonicalByTarget[$targetKey])) {
                throw new PublicationException(
                    'duplicate_canonical_target',
                    409,
                    "Duplicate canonical route for {$targetKey}.",
                    ['target' => $entry->target, 'owner' => $entry->owner, 'locale' => $entry->locale],
                );
            }
            $canonicalByTarget[$targetKey] = $entry;
        }

        $byExternalPath[$entry->normalizedPath] = $entry;
    }

    /**
     * Detects any cycle in a directed path -> path redirect map.
     *
     * @param array<string, string> $edges
     */
    private function assertNoRedirectCycles(array $edges): void
    {
        foreach (array_keys($edges) as $start) {
            $visited = [$start => true];
            $cursor = $edges[$start];
            while ($cursor !== null) {
                if (isset($visited[$cursor])) {
                    throw new PublicationException(
                        'redirect_cycle',
                        409,
                        "Redirect cycle detected involving '{$cursor}'.",
                        ['cycleAt' => $cursor],
                    );
                }
                $visited[$cursor] = true;
                $cursor = $edges[$cursor] ?? null;
            }
        }
    }
}
