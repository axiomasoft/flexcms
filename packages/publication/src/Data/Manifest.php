<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;
use stdClass;

final readonly class Manifest
{
    /**
     * @param  array<string, array<string, int>>  $nodes  nodeId => locale => revision
     * @param  list<RouteEntry>  $routes
     * @param  array<string, array<string, mixed>>  $snapshots
     * @param  list<array<string, mixed>>  $activeExtensions
     * @param  list<array<string, mixed>>  $grants
     * @param  array<string, mixed>  $assets
     * @param  array<string, string>  $fallbackPackages  package => fallbackVariant
     * @param  array<string, array<string, mixed>>  $lockedValues  instance => field => value
     * @param  array<string, array<string, mixed>>  $themeDefaults  blockType => field => value
     * @param  list<string>  $reservedSubtrees
     * @param  list<string>  $domainAliases
     * @param  list<string>  $supportedLocales
     */
    public function __construct(
        public string $installationId,
        public string $siteId,
        public string $locale,
        public int $generation,
        public ?int $baseGeneration,
        public string $release,
        public string $theme,
        public array $nodes,
        public array $routes,
        public array $snapshots,
        public array $activeExtensions,
        public array $grants,
        public array $assets,
        public array $fallbackPackages,
        public string $manifestHash,
        public array $lockedValues = [],
        public array $themeDefaults = [],
        public array $reservedSubtrees = [],
        public array $domainAliases = [],
        public string $canonicalDomain = '',
        public array $supportedLocales = ['ru', 'en'],
    ) {}

    /**
     * Builds a Manifest and computes its deterministic CanonicalJson SHA-256 hash
     * excluding derived HTML, prices, stock, raw files, and manifestHash itself (04-publication.md).
     *
     * @param  array<string, array<string, int>>  $nodes
     * @param  list<RouteEntry>  $routes
     * @param  array<string, array<string, mixed>>  $snapshots
     * @param  list<array<string, mixed>>  $activeExtensions
     * @param  list<array<string, mixed>>  $grants
     * @param  array<string, mixed>  $assets
     * @param  array<string, string>  $fallbackPackages
     * @param  array<string, array<string, mixed>>  $lockedValues
     * @param  array<string, array<string, mixed>>  $themeDefaults
     * @param  list<string>  $reservedSubtrees
     * @param  list<string>  $domainAliases
     * @param  list<string>  $supportedLocales
     */
    public static function create(
        string $installationId,
        string $siteId,
        string $locale,
        int $generation,
        ?int $baseGeneration,
        string $release,
        string $theme,
        array $nodes,
        array $routes,
        array $snapshots = [],
        array $activeExtensions = [],
        array $grants = [],
        array $assets = [],
        array $fallbackPackages = [],
        array $lockedValues = [],
        array $themeDefaults = [],
        array $reservedSubtrees = [],
        array $domainAliases = [],
        string $canonicalDomain = '',
        array $supportedLocales = ['ru', 'en'],
    ): self {
        $sortedNodes = [];
        $nodeKeys = array_keys($nodes);
        sort($nodeKeys, SORT_STRING);
        foreach ($nodeKeys as $nodeId) {
            $locMap = $nodes[$nodeId];
            ksort($locMap, SORT_STRING);
            foreach ($locMap as $loc => $rev) {
                $sortedNodes[(string) $nodeId][(string) $loc] = (int) $rev;
            }
        }

        $sortedGrants = $grants;
        usort($sortedGrants, static function (array $a, array $b): int {
            return strcmp((string) ($a['grantId'] ?? ''), (string) ($b['grantId'] ?? ''))
                ?: ((int) ($a['version'] ?? 0) <=> (int) ($b['version'] ?? 0))
                ?: strcmp((string) ($a['locale'] ?? ''), (string) ($b['locale'] ?? ''))
                ?: strcmp((string) ($a['consumer'] ?? ''), (string) ($b['consumer'] ?? ''))
                ?: strcmp((string) ($a['locationHash'] ?? ''), (string) ($b['locationHash'] ?? ''));
        });

        ksort($snapshots, SORT_STRING);
        ksort($fallbackPackages, SORT_STRING);

        $normLocked = EffectiveValuesResolver::normalizeNestedMap($lockedValues);
        $normThemeDefaults = EffectiveValuesResolver::normalizeNestedMap($themeDefaults);
        $normSubtrees = array_values(array_unique(array_map('strval', $reservedSubtrees)));
        sort($normSubtrees, SORT_STRING);
        $normAliases = array_values(array_unique(array_map(static fn (string $a): string => strtolower($a), $domainAliases)));
        sort($normAliases, SORT_STRING);
        $normLocales = array_values(array_unique(array_map('strval', $supportedLocales)));
        sort($normLocales, SORT_STRING);
        $normDomain = strtolower($canonicalDomain);

        $payload = self::canonicalBody(
            installationId: $installationId,
            siteId: $siteId,
            locale: $locale,
            generation: $generation,
            baseGeneration: $baseGeneration,
            release: $release,
            theme: $theme,
            nodes: $sortedNodes,
            routes: $routes,
            snapshots: $snapshots,
            activeExtensions: $activeExtensions,
            grants: $sortedGrants,
            assets: $assets,
            fallbackPackages: $fallbackPackages,
            lockedValues: $normLocked,
            themeDefaults: $normThemeDefaults,
            reservedSubtrees: $normSubtrees,
            domainAliases: $normAliases,
            canonicalDomain: $normDomain,
            supportedLocales: $normLocales,
        );

        $hash = CanonicalJson::hash($payload);

        return new self(
            installationId: $installationId,
            siteId: $siteId,
            locale: $locale,
            generation: $generation,
            baseGeneration: $baseGeneration,
            release: $release,
            theme: $theme,
            nodes: $sortedNodes,
            routes: array_values($routes),
            snapshots: $snapshots,
            activeExtensions: array_values($activeExtensions),
            grants: array_values($sortedGrants),
            assets: $assets,
            fallbackPackages: $fallbackPackages,
            manifestHash: $hash,
            lockedValues: $normLocked,
            themeDefaults: $normThemeDefaults,
            reservedSubtrees: $normSubtrees,
            domainAliases: $normAliases,
            canonicalDomain: $normDomain,
            supportedLocales: $normLocales,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return self::canonicalBody(
            installationId: $this->installationId,
            siteId: $this->siteId,
            locale: $this->locale,
            generation: $this->generation,
            baseGeneration: $this->baseGeneration,
            release: $this->release,
            theme: $this->theme,
            nodes: $this->nodes,
            routes: $this->routes,
            snapshots: $this->snapshots,
            activeExtensions: $this->activeExtensions,
            grants: $this->grants,
            assets: $this->assets,
            fallbackPackages: $this->fallbackPackages,
            lockedValues: $this->lockedValues,
            themeDefaults: $this->themeDefaults,
            reservedSubtrees: $this->reservedSubtrees,
            domainAliases: $this->domainAliases,
            canonicalDomain: $this->canonicalDomain,
            supportedLocales: $this->supportedLocales,
        );
    }

    public function canonicalJson(): string
    {
        return CanonicalJson::encode($this->toArray());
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

        $nodes = [];
        foreach (($data['nodes'] ?? []) as $nodeId => $locMap) {
            if (is_array($locMap)) {
                foreach ($locMap as $loc => $rev) {
                    $nodes[(string) $nodeId][(string) $loc] = (int) $rev;
                }
            }
        }

        return self::create(
            installationId: (string) $data['installationId'],
            siteId: (string) $data['siteId'],
            locale: (string) $data['locale'],
            generation: (int) $data['generation'],
            baseGeneration: isset($data['baseGeneration']) ? (int) $data['baseGeneration'] : null,
            release: (string) $data['release'],
            theme: (string) $data['theme'],
            nodes: $nodes,
            routes: $routes,
            snapshots: is_array($data['snapshots'] ?? null) ? $data['snapshots'] : [],
            activeExtensions: is_array($data['activeExtensions'] ?? null) ? array_values($data['activeExtensions']) : [],
            grants: is_array($data['grants'] ?? null) ? array_values($data['grants']) : [],
            assets: is_array($data['assets'] ?? null) ? $data['assets'] : [],
            fallbackPackages: is_array($data['fallbackPackages'] ?? null) ? $data['fallbackPackages'] : [],
            lockedValues: is_array($data['lockedValues'] ?? null) ? $data['lockedValues'] : [],
            themeDefaults: is_array($data['themeDefaults'] ?? null) ? $data['themeDefaults'] : [],
            reservedSubtrees: is_array($data['reservedSubtrees'] ?? null) ? array_values($data['reservedSubtrees']) : [],
            domainAliases: is_array($data['domainAliases'] ?? null) ? array_values($data['domainAliases']) : [],
            canonicalDomain: is_string($data['canonicalDomain'] ?? null) ? $data['canonicalDomain'] : '',
            supportedLocales: is_array($data['supportedLocales'] ?? null) ? array_values($data['supportedLocales']) : ['ru', 'en'],
        );
    }

    /**
     * @param  array<string, array<string, int>>  $nodes
     * @param  list<RouteEntry>  $routes
     * @param  array<string, array<string, mixed>>  $snapshots
     * @param  list<array<string, mixed>>  $activeExtensions
     * @param  list<array<string, mixed>>  $grants
     * @param  array<string, mixed>  $assets
     * @param  array<string, string>  $fallbackPackages
     * @param  array<string, array<string, mixed>>  $lockedValues
     * @param  array<string, array<string, mixed>>  $themeDefaults
     * @param  list<string>  $reservedSubtrees
     * @param  list<string>  $domainAliases
     * @param  list<string>  $supportedLocales
     * @return array<string, mixed>
     */
    private static function canonicalBody(
        string $installationId,
        string $siteId,
        string $locale,
        int $generation,
        ?int $baseGeneration,
        string $release,
        string $theme,
        array $nodes,
        array $routes,
        array $snapshots,
        array $activeExtensions,
        array $grants,
        array $assets,
        array $fallbackPackages,
        array $lockedValues,
        array $themeDefaults,
        array $reservedSubtrees,
        array $domainAliases,
        string $canonicalDomain,
        array $supportedLocales,
    ): array {
        $routeArrays = array_map(static fn (RouteEntry $e): array => $e->toArray(), array_values($routes));

        return [
            'activeExtensions' => array_values($activeExtensions),
            'assets' => $assets === [] ? new stdClass : $assets,
            'baseGeneration' => $baseGeneration,
            'canonicalDomain' => $canonicalDomain,
            'domainAliases' => array_values($domainAliases),
            'fallbackPackages' => $fallbackPackages === [] ? new stdClass : $fallbackPackages,
            'generation' => $generation,
            'grants' => array_values($grants),
            'installationId' => $installationId,
            'locale' => $locale,
            'lockedValues' => $lockedValues === [] ? new stdClass : $lockedValues,
            'nodes' => $nodes === [] ? new stdClass : $nodes,
            'release' => $release,
            'reservedSubtrees' => array_values($reservedSubtrees),
            'routes' => $routeArrays,
            'siteId' => $siteId,
            'snapshots' => $snapshots === [] ? new stdClass : $snapshots,
            'supportedLocales' => array_values($supportedLocales),
            'theme' => $theme,
            'themeDefaults' => $themeDefaults === [] ? new stdClass : $themeDefaults,
        ];
    }
}
