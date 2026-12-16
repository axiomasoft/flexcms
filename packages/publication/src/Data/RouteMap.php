<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class RouteMap
{
    /**
     * @param list<RouteEntry> $entries
     * @param array<string, string> $externalPathToLocale
     * @param list<string> $domainAliases
     * @param list<string> $reservedSubtrees
     * @param list<array{path: string, canonicalUrl: string, locale: string, owner: string, target: string}> $sitemap
     */
    public function __construct(
        public array $entries,
        public array $externalPathToLocale,
        public string $canonicalDomain,
        public array $domainAliases,
        public array $reservedSubtrees,
        public array $sitemap,
        public string $routesHash,
    ) {}

    /** @return list<array<string, mixed>> */
    public function entriesAsArrays(): array
    {
        return array_map(static fn (RouteEntry $e): array => $e->toArray(), $this->entries);
    }
}
