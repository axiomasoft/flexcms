<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\MediaPublication\PreparedGrant;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Exceptions\PublicationException;

final readonly class ChangeSet
{
    /**
     * @param array<string, array<string, int>> $revisions nodeId => locale => revision
     * @param array<string, array<string, mixed>> $snapshots collectionKey => serialized RecordSnapshot array
     * @param list<PreparedGrant> $grants selected prepared grants for confirmation
     * @param array<string, array<string, mixed>> $lockedValuesByInstance instance => field => value
     * @param array<string, array<string, mixed>> $themeDefaultsByBlock blockType => field => value
     * @param list<array<string, mixed>> $activeExtensions
     * @param list<RouteContribution> $routeContributions
     * @param list<string> $reservedPrefixes
     * @param list<string> $reservedSubtrees
     * @param list<array{path: string, locale: string, owner: string, target: string}> $goneEntries
     * @param list<string> $domainAliases
     * @param array<string, array<string, mixed>> $assets
     */
    public function __construct(
        public ?int $baseGeneration,
        public array $revisions,
        public array $snapshots = [],
        public array $grants = [],
        public string $theme = 'agency',
        public string $release = 'b1',
        public string $purpose = 'publish',
        public array $lockedValuesByInstance = [],
        public array $themeDefaultsByBlock = [],
        public array $activeExtensions = [],
        public array $routeContributions = [],
        public array $reservedPrefixes = [],
        public array $reservedSubtrees = [],
        public array $goneEntries = [],
        public ?string $canonicalDomain = null,
        public array $domainAliases = [],
        public ?CatalogRouteAdapter $catalogAdapter = null,
        public array $assets = [],
        public bool $preservePreviousRoutes = true,
    ) {
        if (!in_array($purpose, ['publish', 'rollback', 'extension_fallback', 'extension_enable'], true)) {
            throw new PublicationException('invalid_purpose', 422, "Unsupported publication purpose '{$purpose}'.");
        }
        if ($baseGeneration !== null && $baseGeneration < 1) {
            throw new PublicationException('invalid_base_generation', 422, 'baseGeneration must be >= 1 or null.');
        }
        if ($theme === '' || $release === '') {
            throw new PublicationException('invalid_release_or_theme', 422, 'Theme and release must be non-empty.');
        }
    }

    /**
     * Normalized explicit revisions sorted by nodeId and locale.
     *
     * @return array<string, array<string, int>>
     */
    public function normalizedRevisions(): array
    {
        $out = [];
        $nodes = array_keys($this->revisions);
        sort($nodes, SORT_STRING);
        foreach ($nodes as $nodeId) {
            $locales = $this->revisions[$nodeId];
            ksort($locales, SORT_STRING);
            foreach ($locales as $locale => $rev) {
                $out[(string) $nodeId][(string) $locale] = (int) $rev;
            }
        }

        return $out;
    }
}
