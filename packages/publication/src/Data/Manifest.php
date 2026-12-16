<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\Publication\Internal\CanonicalJson;
use stdClass;

final readonly class Manifest
{
    /**
     * @param array<string, array<string, int>> $nodes nodeId => locale => revision
     * @param list<RouteEntry> $routes
     * @param array<string, array<string, mixed>> $snapshots
     * @param list<array<string, mixed>> $activeExtensions
     * @param list<array<string, mixed>> $grants
     * @param array<string, mixed> $assets
     * @param array<string, string> $fallbackPackages package => fallbackVariant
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
    ) {}

    /**
     * Builds a Manifest and computes its deterministic CanonicalJson SHA-256 hash
     * excluding derived HTML, prices, stock, raw files, and manifestHash itself (04-publication.md).
     *
     * @param array<string, array<string, int>> $nodes
     * @param list<RouteEntry> $routes
     * @param array<string, array<string, mixed>> $snapshots
     * @param list<array<string, mixed>> $activeExtensions
     * @param list<array<string, mixed>> $grants
     * @param array<string, mixed> $assets
     * @param array<string, string> $fallbackPackages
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
                ?: ((int) ($a['version'] ?? 0) <=> (int) ($b['version'] ?? 0));
        });

        ksort($snapshots, SORT_STRING);
        ksort($fallbackPackages, SORT_STRING);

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
        );
    }

    /**
     * @param array<string, array<string, int>> $nodes
     * @param list<RouteEntry> $routes
     * @param array<string, array<string, mixed>> $snapshots
     * @param list<array<string, mixed>> $activeExtensions
     * @param list<array<string, mixed>> $grants
     * @param array<string, mixed> $assets
     * @param array<string, string> $fallbackPackages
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
    ): array {
        $routeArrays = array_map(static fn (RouteEntry $e): array => $e->toArray(), array_values($routes));

        return [
            'activeExtensions' => array_values($activeExtensions),
            'assets' => $assets === [] ? new stdClass() : $assets,
            'baseGeneration' => $baseGeneration,
            'fallbackPackages' => $fallbackPackages === [] ? new stdClass() : $fallbackPackages,
            'generation' => $generation,
            'grants' => array_values($grants),
            'installationId' => $installationId,
            'locale' => $locale,
            'nodes' => $nodes === [] ? new stdClass() : $nodes,
            'release' => $release,
            'routes' => $routeArrays,
            'siteId' => $siteId,
            'snapshots' => $snapshots === [] ? new stdClass() : $snapshots,
            'theme' => $theme,
        ];
    }
}
