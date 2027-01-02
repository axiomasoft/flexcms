<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Publication\Contracts\CatalogRouteAdapter;

final readonly class RouteContributions
{
    public int $releaseNo;

    public int $generation;

    /**
     * @param  list<RouteContribution>  $entries
     * @param  list<string>  $reservedPrefixes
     * @param  list<string>  $reservedSubtrees
     * @param  list<array{path: string, locale: string, owner: string, target: string}>  $goneEntries
     * @param  list<RouteEntry>  $previousRoutes
     * @param  list<string>  $domainAliases
     * @param  list<string>  $supportedLocales
     * @param  list<string>  $replacedRouteOwners
     * @param  list<string>  $previousReservedSubtrees
     * @param  array<string, string>  $documentAliases  Lowercased UUID => manifest key.
     */
    public function __construct(
        ?int $generation = null,
        public string $canonicalDomain = '',
        public array $entries = [],
        public array $reservedPrefixes = [],
        public array $reservedSubtrees = [],
        public array $goneEntries = [],
        public array $previousRoutes = [],
        public array $domainAliases = [],
        public ?CatalogRouteAdapter $catalogAdapter = null,
        public array $supportedLocales = ['ru', 'en'],
        public array $replacedRouteOwners = [],
        public array $previousReservedSubtrees = [],
        public bool $releaseReservedSubtrees = false,
        ?int $releaseNo = null,
        public array $documentAliases = [],
    ) {
        $resolved = $releaseNo ?? $generation ?? 1;
        $this->releaseNo = $resolved;
        $this->generation = $resolved;
    }
}
