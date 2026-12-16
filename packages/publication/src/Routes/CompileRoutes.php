<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Routes;

use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Sites\SiteScope;
use Normalizer;

/**
 * Compiles and validates the complete URL route map for a publication generation (C4 / J4):
 * - Reserves system prefixes & catalog subtrees BEFORE CMS pages.
 * - Single-decode segment validation + UTF-8 + NFC normalization via ext-intl.
 * - Unambiguous locale determination & cross-locale externalPath collision rejection.
 * - Catalog UrlRoutes verification via narrow CatalogRouteAdapter (ZERO Commerz imports in CMS).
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
        'robots.txt',
        'sitemap.xml',
    ];

    /**
     * Normalizes an incoming raw HTTP path (without query) according to C4 rules.
     *
     * @return array{normalized: string, redirectNeeded: bool, rawPath: string}
     */
    public static function normalizeRequestPath(string $rawUri): array
    {
        // 1. Separate query string first.
        $qPos = strpos($rawUri, '?');
        $rawPath = $qPos !== false ? substr($rawUri, 0, $qPos) : $rawUri;

        if ($rawPath === '') {
            $rawPath = '/';
        }
        if ($rawPath[0] !== '/') {
            throw new PublicationException('invalid_path', 400, 'Path must start with /.');
        }

        // Reject backslashes, null bytes, and ASCII control characters in raw path.
        if (str_contains($rawPath, '\\') || str_contains($rawPath, "\0") || preg_match('/[\x00-\x1f\x7f]/', $rawPath) === 1) {
            throw new PublicationException('invalid_path_control', 400, 'Control character or backslash in path.');
        }

        // Reject double-encoded separators (%252F, %255C, %2500) before single decode.
        if (preg_match('/%25(?:2f|5c|00)/i', $rawPath) === 1) {
            throw new PublicationException('double_encoded_separator', 400, 'Double-encoded path separator rejected.');
        }

        // Reject encoded slashes / backslashes / null bytes (%2F, %5C, %00).
        if (preg_match('/%(?:2f|5c|00)/i', $rawPath) === 1) {
            throw new PublicationException('encoded_separator', 400, 'Encoded path separator rejected.');
        }

        // Validate percent-encoding syntax (every % must be followed by two hex digits).
        if (preg_match('/%(?![0-9a-fA-F]{2})/', $rawPath) === 1) {
            throw new PublicationException('invalid_percent_encoding', 400, 'Malformed percent encoding.');
        }

        if ($rawPath === '/') {
            return ['normalized' => '/', 'redirectNeeded' => false, 'rawPath' => '/'];
        }

        $hadTrailingSlash = str_ends_with($rawPath, '/');
        $trimmed = $hadTrailingSlash ? substr($rawPath, 0, -1) : $rawPath;

        // Reject empty internal segments (e.g. /shop//cup or //).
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

            // Decode each segment ONCE.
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
    public static function detectLocale(string $normalizedPath, string $defaultLocale, array $supportedLocales = []): string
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
        $reservedPrefixes = array_values(array_unique(array_map(
            static fn (string $p): string => trim(strtolower($p), '/'),
            [...self::SYSTEM_PREFIXES, ...$contributions->reservedPrefixes],
        )));
        $reservedSubtrees = [];
        foreach ($contributions->reservedSubtrees as $sub) {
            $norm = self::normalizeRequestPath($sub)['normalized'];
            $reservedSubtrees[] = $norm;
        }
        $reservedSubtrees = array_values(array_unique($reservedSubtrees));

        /** @var array<string, RouteEntry> $byExternalPath normalizedPath => RouteEntry */
        $byExternalPath = [];
        /** @var array<string, RouteEntry> $canonicalByTarget "{locale}|{owner}|{target}" => RouteEntry */
        $canonicalByTarget = [];
        /** @var array<string, string> $explicitRedirectGraph fromPath => toPath (for cycle detection!) */
        $explicitRedirectGraph = [];

        // 1. Process explicit non-CMS contributions (e.g. Storefront catalog routes) FIRST,
        // verifying against CatalogRouteAdapter when supplied.
        $catalogEntriesByEntity = [];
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

            if ($contrib->owner === 'store.catalog' && $contrib->entityId !== null && $contrib->entityType !== null) {
                $catalogEntriesByEntity["{$contrib->locale}|{$contrib->entityType}|{$contrib->entityId}"][] = [
                    'path' => $path,
                    'contrib' => $contrib,
                ];
            }

            $entry = new RouteEntry(
                siteId: $scope->siteId,
                locale: $contrib->locale,
                generation: $generation,
                normalizedPath: $path,
                owner: $contrib->owner,
                target: $contrib->target,
                kind: $contrib->kind,
                indexable: $contrib->kind === 'canonical' && $contrib->indexable,
            );

            $this->registerRouteEntry($entry, $byExternalPath, $canonicalByTarget);
        }

        // Verify explicit redirect graph for cycles BEFORE/AFTER rule merging!
        $this->assertNoRedirectCycles($explicitRedirectGraph);

        // Verify catalog routes against CatalogRouteAdapter (Commerz UrlRoutes contract).
        if ($contributions->catalogAdapter !== null) {
            foreach ($catalogEntriesByEntity as $groupKey => $items) {
                [$locale, $entityType, $entityId] = explode('|', $groupKey, 3);
                $adapterCanonical = $contributions->catalogAdapter->findCanonical($scope, $entityType, $entityId, $locale);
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

                $adapterAll = $contributions->catalogAdapter->forEntity($scope, $entityType, $entityId, $locale);
                $knownSlugs = [];
                foreach ($adapterAll as $row) {
                    if ($row['entityId'] !== $entityId) {
                        throw new PublicationException(
                            'catalog_entity_mismatch',
                            409,
                            "Catalog forEntity returned mismatched entityId '{$row['entityId']}' for '{$entityId}'.",
                        );
                    }
                    $knownSlugs[$row['slug']] = $row['isCanonical'];
                }

                foreach ($items as $item) {
                    /** @var RouteContribution $c */
                    $c = $item['contrib'];
                    $path = $item['path'];
                    $leafSlug = ltrim($path, '/');
                    // Extract the catalog-relative slug (last segment or full relative slug).
                    $resolved = $contributions->catalogAdapter->resolve($scope, $leafSlug, $locale);
                    if ($resolved === null) {
                        // Try matching by last segment when catalog prefix moved (e.g. /shop/cup -> cup).
                        $parts = explode('/', $leafSlug);
                        $shortSlug = end($parts) ?: $leafSlug;
                        $resolved = $contributions->catalogAdapter->resolve($scope, $shortSlug, $locale);
                    }
                    if ($resolved === null) {
                        throw new PublicationException(
                            'catalog_route_unverified',
                            409,
                            "Catalog adapter could not resolve '{$path}' for entity '{$entityId}'.",
                        );
                    }
                    if ($resolved['entityId'] !== $entityId) {
                        throw new PublicationException(
                            'catalog_entity_mismatch',
                            409,
                            "Catalog resolve for '{$path}' returned entity '{$resolved['entityId']}' instead of '{$entityId}'.",
                        );
                    }
                    if ($c->kind === 'canonical' && $resolved['kind'] !== 'canonical') {
                        throw new PublicationException(
                            'catalog_canonical_mismatch',
                            409,
                            "Catalog route '{$path}' declared canonical but adapter resolved '{$resolved['kind']}'.",
                        );
                    }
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

        // 4. Carry forward / shorten redirects from previous generation, removing any old redirect arc
        // whose path has been restored as a canonical target (ReverseAlias!).
        foreach ($contributions->previousRoutes as $prev) {
            if ($prev->kind === 'gone') {
                // Keep explicit gone unless restored as canonical or redirect.
                if (!isset($byExternalPath[$prev->normalizedPath])) {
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
                }
                continue;
            }

            $targetKey = "{$prev->locale}|{$prev->owner}|{$prev->target}";
            $currentCanonical = $canonicalByTarget[$targetKey] ?? null;
            if ($currentCanonical === null) {
                // Target no longer exists as canonical in this generation -> do not leave dangling redirect!
                continue;
            }

            if ($prev->normalizedPath === $currentCanonical->normalizedPath) {
                // ReverseAlias: previous redirect (or canonical) path is NOW the canonical path again!
                // Its old redirect arc is dropped; canonical entry already occupies this path.
                continue;
            }

            if (isset($byExternalPath[$prev->normalizedPath])) {
                // Already occupied by a new canonical or explicit route (check conflict only if same owner/different target handled above).
                continue;
            }

            // Shorten directly to current canonical target (single-hop 301!).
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

        // 5. Final integrity verification over the complete compiled route set:
        //    - Every redirect MUST have a matching canonical (locale, owner, target)
        //    - No redirect points to itself (no 1-cycle) and no redirect chain exists
        $redirectPairs = [];
        foreach ($byExternalPath as $entry) {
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

        // Sort deterministically by locale then normalized_path.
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
     * @param array<string, Revision> $pages
     */
    private function computePagePath(string $defaultLocale, string $locale, string $nodeId, array $pages): string
    {
        $segments = [];
        $cursor = $nodeId;
        while ($cursor !== null) {
            $rev = $pages[$cursor] ?? null;
            if ($rev === null || !$rev->body instanceof PageBody) {
                throw new PublicationException('dangling_parent', 422, "Missing page '{$cursor}' while building path.");
            }
            $slug = $rev->body->slug;
            if ($slug === 'home' && $rev->body->parentId === null) {
                // Root page maps to '/' (or '/{locale}' for secondary locale).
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
