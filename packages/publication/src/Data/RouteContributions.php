<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\Publication\Contracts\CatalogRouteAdapter;

final readonly class RouteContributions
{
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
     */
    public function __construct(
        public int $generation,
        public string $canonicalDomain,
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
    ) {}
}
