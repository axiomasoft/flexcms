<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Publication\Internal\CanonicalJson;
use Flex\Publication\Internal\EffectiveValuesResolver;
use stdClass;

final readonly class Manifest
{
    public int $generation;

    public ?int $baseGeneration;

    /** @var array<string, array<string, int>> */
    public array $nodes;

    /** @var list<array<string, mixed>|string> */
    public array $grants;

    /**
     * @param  array<string, array<string, int>>  $documents  documentId => locale => revision
     * @param  list<RouteEntry>  $routes
     * @param  array<string, array<string, mixed>>  $snapshots
     * @param  list<array<string, mixed>>  $activeExtensions
     * @param  list<array<string, mixed>|string>  $placements
     * @param  array<string, mixed>  $assets
     * @param  array<string, string>  $fallbackPackages  package => fallbackVariant
     * @param  array<string, array<string, mixed>>  $lockedValues  instance => field => value
     * @param  array<string, array<string, mixed>>  $themeDefaults  blockType => field => value
     * @param  list<string>  $reservedSubtrees
     * @param  list<string>  $domainAliases
     * @param  list<string>|null  $sharedDocumentIds  Non-page documents, absent on releases prepared before this index.
     * @param  list<string>  $supportedLocales
     */
    public function __construct(
        public string $installationId,
        public string $siteId,
        public string $locale,
        public int $releaseNo,
        public ?int $baseReleaseNo,
        public string $release,
        public string $theme,
        public array $documents,
        public array $routes,
        public array $snapshots,
        public array $activeExtensions,
        public array $placements,
        public array $assets,
        public array $fallbackPackages,
        public string $manifestHash,
        public array $lockedValues = [],
        public array $themeDefaults = [],
        public array $reservedSubtrees = [],
        public array $domainAliases = [],
        public string $canonicalDomain = '',
        public array $supportedLocales = ['ru', 'en'],
        public ?array $sharedDocumentIds = null,
    ) {
        $this->generation = $releaseNo;
        $this->baseGeneration = $baseReleaseNo;
        $this->nodes = $documents;
        $this->grants = $placements;
    }

    /**
     * Builds a Manifest satisfying DDL-04 `pub_releases_hash_ck` (`documents` object,
     * `routes` array, `placements` array) and computes its deterministic CanonicalJson SHA-256 hash.
     *
     * @param  array<string, array<string, int>>  $documents
     * @param  list<RouteEntry>  $routes
     * @param  array<string, array<string, mixed>>  $snapshots
     * @param  list<array<string, mixed>>  $activeExtensions
     * @param  list<array<string, mixed>|string>  $placements
     * @param  array<string, mixed>  $assets
     * @param  array<string, string>  $fallbackPackages
     * @param  array<string, array<string, mixed>>  $lockedValues
     * @param  array<string, array<string, mixed>>  $themeDefaults
     * @param  list<string>  $reservedSubtrees
     * @param  list<string>  $domainAliases
     * @param  list<string>|null  $sharedDocumentIds  Non-page documents, absent on releases prepared before this index.
     * @param  list<string>  $supportedLocales
     */
    public static function create(
        string $installationId,
        string $siteId,
        string $locale,
        int $releaseNo,
        ?int $baseReleaseNo,
        string $release,
        string $theme,
        array $documents,
        array $routes,
        array $snapshots = [],
        array $activeExtensions = [],
        array $placements = [],
        array $assets = [],
        array $fallbackPackages = [],
        array $lockedValues = [],
        array $themeDefaults = [],
        array $reservedSubtrees = [],
        array $domainAliases = [],
        string $canonicalDomain = '',
        array $supportedLocales = ['ru', 'en'],
        ?array $sharedDocumentIds = null,
    ): self {
        $sortedDocs = [];
        $docKeys = array_keys($documents);
        sort($docKeys, SORT_STRING);
        foreach ($docKeys as $docId) {
            $locMap = $documents[$docId];
            ksort($locMap, SORT_STRING);
            foreach ($locMap as $loc => $rev) {
                $sortedDocs[$docId][$loc] = $rev;
            }
        }

        $sortedPlacements = $placements;
        usort($sortedPlacements, static function (array|string $a, array|string $b): int {
            if (is_string($a) && is_string($b)) {
                return strcmp($a, $b);
            }
            if (is_string($a)) {
                return -1;
            }
            if (is_string($b)) {
                return 1;
            }
            $cmp = strcmp((string) ($a['grantId'] ?? $a['placementId'] ?? ''), (string) ($b['grantId'] ?? $b['placementId'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = (int) ($a['version'] ?? 0) <=> (int) ($b['version'] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string) ($a['locale'] ?? ''), (string) ($b['locale'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string) ($a['consumer'] ?? ''), (string) ($b['consumer'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) ($a['locationHash'] ?? ''), (string) ($b['locationHash'] ?? ''));
        });

        ksort($snapshots, SORT_STRING);
        ksort($fallbackPackages, SORT_STRING);

        $normLocked = EffectiveValuesResolver::normalizeNestedMap($lockedValues);
        $normThemeDefaults = EffectiveValuesResolver::normalizeNestedMap($themeDefaults);
        $normSubtrees = array_values(array_unique(array_map(strval(...), $reservedSubtrees)));
        sort($normSubtrees, SORT_STRING);
        $normAliases = array_values(array_unique(array_map(strtolower(...), $domainAliases)));
        sort($normAliases, SORT_STRING);
        $normLocales = array_values(array_unique(array_map(strval(...), $supportedLocales)));
        sort($normLocales, SORT_STRING);
        $normDomain = strtolower($canonicalDomain);
        if ($sharedDocumentIds !== null) {
            foreach ($sharedDocumentIds as $id) {
                if (! isset($sortedDocs[$id])) {
                    throw new \InvalidArgumentException('A shared document must belong to this release.');
                }
            }
            sort($sharedDocumentIds, SORT_STRING);
        }

        $payload = self::canonicalBody(
            installationId: $installationId,
            siteId: $siteId,
            locale: $locale,
            releaseNo: $releaseNo,
            baseReleaseNo: $baseReleaseNo,
            release: $release,
            theme: $theme,
            documents: $sortedDocs,
            routes: $routes,
            snapshots: $snapshots,
            activeExtensions: $activeExtensions,
            placements: $sortedPlacements,
            assets: $assets,
            fallbackPackages: $fallbackPackages,
            lockedValues: $normLocked,
            themeDefaults: $normThemeDefaults,
            reservedSubtrees: $normSubtrees,
            domainAliases: $normAliases,
            canonicalDomain: $normDomain,
            supportedLocales: $normLocales,
            sharedDocumentIds: $sharedDocumentIds,
        );

        $payload['documents'] = $sortedDocs === [] ? new stdClass : (object) $sortedDocs;
        $hash = CanonicalJson::hash($payload);

        return new self(
            installationId: $installationId,
            siteId: $siteId,
            locale: $locale,
            releaseNo: $releaseNo,
            baseReleaseNo: $baseReleaseNo,
            release: $release,
            theme: $theme,
            documents: $sortedDocs,
            routes: $routes,
            snapshots: $snapshots,
            activeExtensions: $activeExtensions,
            placements: $sortedPlacements,
            assets: $assets,
            fallbackPackages: $fallbackPackages,
            manifestHash: $hash,
            lockedValues: $normLocked,
            themeDefaults: $normThemeDefaults,
            reservedSubtrees: $normSubtrees,
            domainAliases: $normAliases,
            canonicalDomain: $normDomain,
            supportedLocales: $normLocales,
            sharedDocumentIds: $sharedDocumentIds,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return self::canonicalBody(
            installationId: $this->installationId,
            siteId: $this->siteId,
            locale: $this->locale,
            releaseNo: $this->releaseNo,
            baseReleaseNo: $this->baseReleaseNo,
            release: $this->release,
            theme: $this->theme,
            documents: $this->documents,
            routes: $this->routes,
            snapshots: $this->snapshots,
            activeExtensions: $this->activeExtensions,
            placements: $this->placements,
            assets: $this->assets,
            fallbackPackages: $this->fallbackPackages,
            lockedValues: $this->lockedValues,
            themeDefaults: $this->themeDefaults,
            reservedSubtrees: $this->reservedSubtrees,
            domainAliases: $this->domainAliases,
            canonicalDomain: $this->canonicalDomain,
            supportedLocales: $this->supportedLocales,
            sharedDocumentIds: $this->sharedDocumentIds,
        );
    }

    public function canonicalJson(): string
    {
        $payload = $this->toArray();
        $payload['documents'] = $this->documents === [] ? new stdClass : (object) $this->documents;

        return CanonicalJson::encode($payload);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $routes = [];
        foreach (($data['routes'] ?? []) as $r) {
            if (is_array($r)) {
                $routes[] = RouteEntry::fromArray($r);
            }
        }

        $documents = [];
        $rawDocs = $data['documents'] ?? $data['nodes'] ?? [];
        if ($rawDocs instanceof stdClass) {
            $rawDocs = get_object_vars($rawDocs);
        }
        if (is_array($rawDocs)) {
            foreach ($rawDocs as $docId => $locMap) {
                if ($locMap instanceof stdClass) {
                    $locMap = get_object_vars($locMap);
                }
                if (is_array($locMap)) {
                    foreach ($locMap as $loc => $rev) {
                        $documents[(string) $docId][(string) $loc] = (int) $rev;
                    }
                }
            }
        }

        $shared = $data['sharedDocumentIds'] ?? null;
        if ($shared !== null && (! is_array($shared) || ! array_is_list($shared) || array_filter($shared, is_string(...)) !== $shared)) {
            throw new \InvalidArgumentException('Expected a list of shared document IDs.');
        }

        $rawPlacements = $data['placements'] ?? $data['grants'] ?? [];
        $placements = [];
        if (is_array($rawPlacements)) {
            foreach ($rawPlacements as $p) {
                if (is_string($p)) {
                    $placements[] = $p;
                } elseif (is_array($p)) {
                    foreach (array_keys($p) as $key) {
                        if (! is_string($key)) {
                            throw new \InvalidArgumentException('Placement fields must have string keys.');
                        }
                    }
                    /** @var array<string, mixed> $p */
                    $placements[] = $p;
                }
            }
        }

        $rawRel = $data['releaseNo'] ?? $data['generation'] ?? 1;
        $rawBase = $data['baseReleaseNo'] ?? $data['baseGeneration'] ?? null;

        return self::create(
            installationId: (string) ($data['installationId'] ?? ''),
            siteId: (string) ($data['siteId'] ?? ''),
            locale: (string) ($data['locale'] ?? 'ru'),
            releaseNo: is_int($rawRel) || is_string($rawRel) ? (int) $rawRel : 1,
            baseReleaseNo: is_int($rawBase) || is_string($rawBase) ? (int) $rawBase : null,
            release: (string) ($data['release'] ?? 'b1'),
            theme: (string) ($data['theme'] ?? 'agency'),
            documents: $documents,
            routes: $routes,
            snapshots: self::nestedMap($data['snapshots'] ?? null),
            activeExtensions: is_array($data['activeExtensions'] ?? null) ? array_values($data['activeExtensions']) : [],
            placements: $placements,
            assets: self::stringKeyedArray(self::objectToArray($data['assets'] ?? [])),
            fallbackPackages: self::stringMap(self::objectToArray($data['fallbackPackages'] ?? [])),
            lockedValues: self::nestedMap($data['lockedValues'] ?? null),
            themeDefaults: self::nestedMap($data['themeDefaults'] ?? null),
            reservedSubtrees: is_array($data['reservedSubtrees'] ?? null) ? array_values($data['reservedSubtrees']) : [],
            domainAliases: is_array($data['domainAliases'] ?? null) ? array_values($data['domainAliases']) : [],
            canonicalDomain: is_string($data['canonicalDomain'] ?? null) ? $data['canonicalDomain'] : '',
            supportedLocales: is_array($data['supportedLocales'] ?? null) ? array_values($data['supportedLocales']) : ['ru', 'en'],
            sharedDocumentIds: $shared,
        );
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, string>
     */
    private static function stringMap(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }

    /** @return array<mixed> */
    private static function objectToArray(mixed $input): array
    {
        if ($input instanceof stdClass) {
            return get_object_vars($input);
        }

        return is_array($input) ? $input : [];
    }

    /** @return array<string, array<string, mixed>> */
    private static function nestedMap(mixed $input): array
    {
        if ($input instanceof stdClass) {
            $input = get_object_vars($input);
        }
        if (! is_array($input)) {
            return [];
        }
        $out = [];
        foreach ($input as $key => $value) {
            if ($value instanceof stdClass) {
                $value = get_object_vars($value);
            }
            if (is_array($value)) {
                $out[(string) $key] = self::stringKeyedArray($value);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, int>>  $documents
     * @param  list<RouteEntry>  $routes
     * @param  array<string, array<string, mixed>>  $snapshots
     * @param  list<array<string, mixed>>  $activeExtensions
     * @param  list<array<string, mixed>|string>  $placements
     * @param  array<string, mixed>  $assets
     * @param  array<string, string>  $fallbackPackages
     * @param  array<string, array<string, mixed>>  $lockedValues
     * @param  array<string, array<string, mixed>>  $themeDefaults
     * @param  list<string>  $reservedSubtrees
     * @param  list<string>  $domainAliases
     * @param  list<string>|null  $sharedDocumentIds  Non-page documents, absent on releases prepared before this index.
     * @param  list<string>  $supportedLocales
     * @return array<string, mixed>
     */
    private static function canonicalBody(
        string $installationId,
        string $siteId,
        string $locale,
        int $releaseNo,
        ?int $baseReleaseNo,
        string $release,
        string $theme,
        array $documents,
        array $routes,
        array $snapshots,
        array $activeExtensions,
        array $placements,
        array $assets,
        array $fallbackPackages,
        array $lockedValues,
        array $themeDefaults,
        array $reservedSubtrees,
        array $domainAliases,
        string $canonicalDomain,
        array $supportedLocales,
        ?array $sharedDocumentIds,
    ): array {
        $routeArrays = array_map(static fn (RouteEntry $e): array => $e->toArray(), $routes);

        return [
            'activeExtensions' => $activeExtensions,
            'assets' => $assets === [] ? new stdClass : $assets,
            'baseReleaseNo' => $baseReleaseNo,
            'canonicalDomain' => $canonicalDomain,
            'documents' => $documents === [] ? new stdClass : $documents,
            'domainAliases' => $domainAliases,
            'fallbackPackages' => $fallbackPackages === [] ? new stdClass : $fallbackPackages,
            'installationId' => $installationId,
            'locale' => $locale,
            'lockedValues' => $lockedValues === [] ? new stdClass : $lockedValues,
            'placements' => $placements,
            'release' => $release,
            'releaseNo' => $releaseNo,
            'reservedSubtrees' => $reservedSubtrees,
            'routes' => $routeArrays,
            // Omitting the field preserves the canonical bytes and digest of stored releases.
            ...($sharedDocumentIds === null ? [] : ['sharedDocumentIds' => $sharedDocumentIds]),
            'siteId' => $siteId,
            'snapshots' => $snapshots === [] ? new stdClass : $snapshots,
            'supportedLocales' => $supportedLocales,
            'theme' => $theme,
            'themeDefaults' => $themeDefaults === [] ? new stdClass : $themeDefaults,
        ];
    }
}
