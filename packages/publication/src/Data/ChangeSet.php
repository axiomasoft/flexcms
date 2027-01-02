<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Media\Publication\PreparedPlacement;
use Flex\Publication\Contracts\CatalogRouteAdapter;
use Flex\Publication\Exceptions\PublicationException;

/**
 * What changes in the next release. Theme and block release inherit from the active release;
 * domain and locales follow the site settings on publish unless explicitly supplied.
 */
final readonly class ChangeSet
{
    public ?int $baseReleaseNo;

    /**
     * @param  array<string, array<string, int>>  $revisions  documentId => locale => revision
     * @param  array<string, array<string, mixed>>  $snapshots  collectionKey => serialized RecordSnapshot array
     * @param  list<PreparedPlacement>  $grants  selected prepared placements for confirmation
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance  instance => field => value
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock  blockType => field => value
     * @param  list<array<string, mixed>>  $activeExtensions
     * @param  list<RouteContribution>  $routeContributions
     * @param  list<string>  $reservedPrefixes
     * @param  list<array{path: string, locale: string, owner: string, target: string}>  $goneEntries
     * @param  list<string>  $domainAliases
     * @param  array<string, mixed>  $assets
     * @param  list<string>  $supportedLocales
     * @param  array<string, array<string, int>>  $withdrawals  documentId => locale => expected active revision
     * @param  list<string>  $replacedRouteOwners
     */
    public function __construct(
        public ?int $baseGeneration,
        public array $revisions,
        public array $snapshots = [],
        public array $grants = [],
        public ?string $theme = null,
        public ?string $release = null,
        public string $purpose = 'publish',
        public array $lockedValuesByInstance = [],
        public array $themeDefaultsByBlock = [],
        public array $activeExtensions = [],
        public array $routeContributions = [],
        public array $reservedPrefixes = [],
        public array $goneEntries = [],
        public ?string $canonicalDomain = null,
        public array $domainAliases = [],
        public ?CatalogRouteAdapter $catalogAdapter = null,
        public array $assets = [],
        public bool $preservePreviousRoutes = true,
        public array $supportedLocales = [],
        public array $replacedRouteOwners = [],
        public bool $releaseReservedSubtrees = false,
        public array $withdrawals = [],
        public ?string $defaultLocale = null,
    ) {
        $this->baseReleaseNo = $baseGeneration;
        if (! in_array($purpose, ['publish', 'rollback', 'extension_fallback', 'extension_enable'], true)) {
            throw new PublicationException('invalid_purpose', 422, "Unsupported publication purpose '{$purpose}'.");
        }
        if ($baseGeneration !== null && $baseGeneration < 1) {
            throw new PublicationException('invalid_base_release_no', 422, 'baseReleaseNo must be >= 1 or null.');
        }
        if ($theme === '' || $release === '') {
            throw new PublicationException('invalid_release_or_theme', 422, 'Theme and release must be non-empty.');
        }
        if ($defaultLocale === '') {
            throw new PublicationException('invalid_locale', 422, 'Default locale must be non-empty.');
        }
    }

    /**
     * @param  array<string, string>  $names  New name by the current one. Others stay.
     */
    public function renameDocuments(array $names): self
    {
        return $names === [] ? $this : clone($this, [
            'revisions' => self::renameKeys($this->revisions, $names),
            'withdrawals' => self::renameKeys($this->withdrawals, $names),
        ]);
    }

    /**
     * @param  array<string, array<string, int>>  $documents
     * @param  array<string, string>  $names
     * @return array<string, array<string, int>>
     */
    private static function renameKeys(array $documents, array $names): array
    {
        $out = [];
        foreach ($documents as $id => $locales) {
            $name = $names[$id] ?? $id;
            if (isset($out[$name])) {
                throw new PublicationException('duplicate_document', 422, "The change set names document '{$name}' twice.");
            }
            $out[$name] = $locales;
        }

        return $out;
    }

    /**
     * Normalized explicit revisions sorted by documentId and locale.
     *
     * @return array<string, array<string, int>>
     */
    public function normalizedRevisions(): array
    {
        return self::normalizeRevisionMap($this->revisions);
    }

    /**
     * Preparation and publication must agree on ordering and omit documents without revisions.
     *
     * @internal
     *
     * @param  array<string, array<string, int>>  $revisions
     * @return array<string, array<string, int>>
     */
    public static function normalizeRevisionMap(array $revisions): array
    {
        $out = [];
        ksort($revisions, SORT_STRING);
        foreach ($revisions as $docId => $locales) {
            ksort($locales, SORT_STRING);
            foreach ($locales as $locale => $revision) {
                $out[$docId][$locale] = $revision;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toCacheArray(): array
    {
        return [
            'baseReleaseNo' => $this->baseReleaseNo,
            'baseGeneration' => $this->baseGeneration,
            'revisions' => $this->normalizedRevisions(),
            'snapshots' => $this->snapshots,
            'grants' => array_map(static fn (PreparedPlacement $g): array => $g->toArray(), $this->grants),
            'theme' => $this->theme,
            'release' => $this->release,
            'purpose' => $this->purpose,
            'lockedValuesByInstance' => $this->lockedValuesByInstance,
            'themeDefaultsByBlock' => $this->themeDefaultsByBlock,
            'activeExtensions' => $this->activeExtensions,
            'routeContributions' => array_map(static fn (RouteContribution $c): array => [
                'locale' => $c->locale,
                'path' => $c->path,
                'owner' => $c->owner,
                'target' => $c->target,
                'kind' => $c->kind,
                'indexable' => $c->indexable,
                'entityId' => $c->entityId,
                'entityType' => $c->entityType,
                'redirectToPath' => $c->redirectToPath,
            ], $this->routeContributions),
            'reservedPrefixes' => $this->reservedPrefixes,
            'goneEntries' => $this->goneEntries,
            'canonicalDomain' => $this->canonicalDomain,
            'domainAliases' => $this->domainAliases,
            'assets' => $this->assets,
            'preservePreviousRoutes' => $this->preservePreviousRoutes,
            'supportedLocales' => $this->supportedLocales,
            'replacedRouteOwners' => $this->replacedRouteOwners,
            'releaseReservedSubtrees' => $this->releaseReservedSubtrees,
            'withdrawals' => $this->withdrawals,
            'defaultLocale' => $this->defaultLocale,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromCacheArray(array $data, ?CatalogRouteAdapter $catalogAdapter = null): self
    {
        $grants = [];
        foreach (($data['grants'] ?? []) as $g) {
            if (! is_array($g)) {
                continue;
            }
            if (! isset($g['fileRef'])) {
                throw new PublicationException('candidate_expired', 409, 'Prepare the release again with versioned image placements.');
            }
            $grants[] = PreparedPlacement::fromManifest($g);
        }

        $contribs = [];
        foreach (($data['routeContributions'] ?? []) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $contribs[] = new RouteContribution(
                locale: (string) $c['locale'],
                path: (string) $c['path'],
                owner: (string) $c['owner'],
                target: (string) $c['target'],
                kind: (string) ($c['kind'] ?? 'canonical'),
                indexable: (bool) ($c['indexable'] ?? true),
                entityId: isset($c['entityId']) ? (string) $c['entityId'] : null,
                entityType: isset($c['entityType']) ? (string) $c['entityType'] : null,
                redirectToPath: isset($c['redirectToPath']) ? (string) $c['redirectToPath'] : null,
            );
        }

        $rawRevisions = is_array($data['revisions'] ?? null) ? $data['revisions'] : [];
        $revisions = [];
        foreach ($rawRevisions as $docId => $locales) {
            if (! is_array($locales)) {
                continue;
            }
            foreach ($locales as $locale => $rev) {
                if (is_int($rev)) {
                    $revisions[(string) $docId][(string) $locale] = $rev;
                }
            }
        }

        $rawWithdrawals = is_array($data['withdrawals'] ?? null) ? $data['withdrawals'] : [];
        $withdrawals = [];
        foreach ($rawWithdrawals as $docId => $locales) {
            if (! is_array($locales)) {
                continue;
            }
            foreach ($locales as $locale => $rev) {
                if (is_int($rev)) {
                    $withdrawals[(string) $docId][(string) $locale] = $rev;
                }
            }
        }

        $rawBase = $data['baseReleaseNo'] ?? $data['baseGeneration'] ?? null;

        return new self(
            baseGeneration: is_int($rawBase) || is_string($rawBase) ? (int) $rawBase : null,
            revisions: $revisions,
            snapshots: self::nestedMap($data['snapshots'] ?? null),
            grants: $grants,
            theme: isset($data['theme']) ? (string) $data['theme'] : null,
            release: isset($data['release']) ? (string) $data['release'] : null,
            purpose: (string) ($data['purpose'] ?? 'publish'),
            lockedValuesByInstance: self::nestedMap($data['lockedValuesByInstance'] ?? null),
            themeDefaultsByBlock: self::nestedMap($data['themeDefaultsByBlock'] ?? null),
            activeExtensions: is_array($data['activeExtensions'] ?? null) ? array_values($data['activeExtensions']) : [],
            routeContributions: $contribs,
            reservedPrefixes: is_array($data['reservedPrefixes'] ?? null) ? array_values($data['reservedPrefixes']) : [],
            goneEntries: is_array($data['goneEntries'] ?? null) ? array_values($data['goneEntries']) : [],
            canonicalDomain: isset($data['canonicalDomain']) ? (string) $data['canonicalDomain'] : null,
            domainAliases: is_array($data['domainAliases'] ?? null) ? array_values($data['domainAliases']) : [],
            catalogAdapter: $catalogAdapter,
            assets: self::stringKeyedArray(is_array($data['assets'] ?? null) ? $data['assets'] : []),
            preservePreviousRoutes: (bool) ($data['preservePreviousRoutes'] ?? true),
            supportedLocales: is_array($data['supportedLocales'] ?? null) ? array_values($data['supportedLocales']) : [],
            replacedRouteOwners: is_array($data['replacedRouteOwners'] ?? null) ? array_values($data['replacedRouteOwners']) : [],
            releaseReservedSubtrees: (bool) ($data['releaseReservedSubtrees'] ?? false),
            withdrawals: $withdrawals,
            defaultLocale: isset($data['defaultLocale']) && is_string($data['defaultLocale']) ? $data['defaultLocale'] : null,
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

    /** @return array<string, array<string, mixed>> */
    private static function nestedMap(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $out = [];
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $out[(string) $key] = self::stringKeyedArray($value);
            }
        }

        return $out;
    }
}
