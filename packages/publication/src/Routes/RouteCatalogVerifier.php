<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Routes;

use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\SiteScope;
use Illuminate\Support\Str;

/**
 * Verifies store.catalog route contributions against CatalogRouteAdapter both
 * during route compilation and right before CAS commit (T11-R1-10).
 */
final class RouteCatalogVerifier
{
    /**
     * Strictly verifies a group of catalog contributions for one entity against CatalogRouteAdapter (T11-R1-10).
     *
     * @param  list<array{path: string, contrib: RouteContribution}>  $items
     * @param  list<string>  $reservedSubtrees
     */
    public static function verifyEntityGroup(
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

        $knownSlugs = self::loadKnownSlugs($scope, $adapter, $entityType, $entityId, $locale);

        $canonicalSlug = (string) $adapterCanonical['slug'];
        if (! array_key_exists($canonicalSlug, $knownSlugs) || $knownSlugs[$canonicalSlug] !== true) {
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

        if (! $sawCanonical) {
            throw new PublicationException(
                'catalog_canonical_missing',
                409,
                "Catalog contributions for '{$entityId}' did not include its canonical route '{$canonicalSlug}'.",
            );
        }

        return (string) $adapterCanonical['entityId'];
    }

    /**
     * Re-verifies all store.catalog routes against the CatalogRouteAdapter right before CAS commit (T11-R1-10).
     *
     * @param  list<RouteEntry>  $entries
     * @param  array<string, array{entityType: string, entityId: string, locale: string, canonicalSlug: string}>  $catalogVerifications
     * @param  list<string>  $reservedSubtrees
     */
    public static function reverifyBeforeCommit(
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

        $metaByLocaleTarget = [];
        foreach ($catalogVerifications as $v) {
            $metaByLocaleTarget["{$v['locale']}|{$v['entityId']}"] = $v;
        }

        $grouped = [];
        foreach ($catalogEntries as $entry) {
            $meta = $metaByLocaleTarget["{$entry->locale}|{$entry->target}"] ?? null;
            if ($meta === null && ! Str::isUuid($entry->target)) {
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

            $knownSlugs = self::loadKnownSlugs($scope, $adapter, $entityType, $entityId, $locale);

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
     * @return array<string, bool>
     */
    private static function loadKnownSlugs(
        SiteScope $scope,
        CatalogRouteAdapter $adapter,
        string $entityType,
        string $entityId,
        string $locale,
    ): array {
        $knownSlugs = [];
        foreach ($adapter->forEntity($scope, $entityType, $entityId, $locale) as $row) {
            if ($row['entityId'] !== $entityId) {
                throw new PublicationException(
                    'catalog_entity_mismatch',
                    409,
                    "Catalog forEntity returned mismatched entityId '{$row['entityId']}' for '{$entityId}'.",
                );
            }
            $knownSlugs[(string) $row['slug']] = (bool) $row['isCanonical'];
        }

        return $knownSlugs;
    }

    /**
     * @param  list<string>  $reservedSubtrees
     * @return list<string>
     */
    public static function extractSlugCandidates(string $normalizedPath, string $locale, array $reservedSubtrees): array
    {
        $fullNoSlash = ltrim($normalizedPath, '/');
        $candidates = [$fullNoSlash];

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
     * @param  array<string, bool>  $knownSlugs
     * @param  list<string>  $reservedSubtrees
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
        foreach (self::extractSlugCandidates($normalizedPath, $locale, $reservedSubtrees) as $slug) {
            if (! array_key_exists($slug, $knownSlugs)) {
                continue;
            }
            $resolved = $adapter->resolve($scope, $slug, $locale);
            if ($resolved !== null) {
                return ['slug' => $slug, 'resolved' => $resolved];
            }
        }

        return null;
    }
}
