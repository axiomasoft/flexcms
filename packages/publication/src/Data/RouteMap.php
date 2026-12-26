<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class RouteMap
{
    /**
     * @param  list<RouteEntry>  $entries
     * @param  array<string, string>  $externalPathToLocale
     * @param  list<string>  $domainAliases
     * @param  list<string>  $reservedSubtrees
     * @param  list<array{path: string, canonicalUrl: string, locale: string, owner: string, target: string}>  $sitemap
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

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'entries' => $this->entriesAsArrays(),
            'externalPathToLocale' => $this->externalPathToLocale,
            'canonicalDomain' => $this->canonicalDomain,
            'domainAliases' => $this->domainAliases,
            'reservedSubtrees' => $this->reservedSubtrees,
            'sitemap' => $this->sitemap,
            'routesHash' => $this->routesHash,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $entries = [];
        foreach (($data['entries'] ?? []) as $row) {
            if (is_array($row)) {
                $entries[] = RouteEntry::fromArray($row);
            }
        }

        return new self(
            entries: $entries,
            externalPathToLocale: is_array($data['externalPathToLocale'] ?? null) ? $data['externalPathToLocale'] : [],
            canonicalDomain: (string) ($data['canonicalDomain'] ?? ''),
            domainAliases: is_array($data['domainAliases'] ?? null) ? array_values($data['domainAliases']) : [],
            reservedSubtrees: is_array($data['reservedSubtrees'] ?? null) ? array_values($data['reservedSubtrees']) : [],
            sitemap: is_array($data['sitemap'] ?? null) ? array_values($data['sitemap']) : [],
            routesHash: (string) ($data['routesHash'] ?? ''),
        );
    }
}
