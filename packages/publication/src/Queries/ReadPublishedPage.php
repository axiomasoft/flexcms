<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use Closure;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\InMemoryPageCache;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\ConfirmedSnapshot;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointSelection;
use Studio\Pickup\Queries\RecordSnapshot;

/**
 * Single-head public page reader (PHP + Blade HTML) for M3 (C4/C5/J2/J3/J4):
 * - Captures pub_heads ONCE per request and holds immutable manifest + revisions for the entire response.
 * - Never mixes two generations (CrossingRead).
 * - Always re-checks media grants, C10 RestrictionJournal, and ExtensionGate even on cache hit.
 * - Returns Cache-Control: private, no-store (never 304); 503 if active head cannot be confirmed.
 */
final class ReadPublishedPage
{
    public function __construct(
        private readonly GenerationRows $generations,
        private readonly DocumentRows $documentRows,
        private readonly BlockRegistry $registry,
        private readonly PageCache $cache,
        private readonly ResolveField $resolveField = new ResolveField(),
        private readonly RenderPage $renderPage = new RenderPage(),
        private readonly ?ListPickupPoints $listPickupPoints = null,
        private readonly ?ExtensionGate $extensionGate = null,
    ) {}

    /**
     * @param ?Closure(int): void $afterHeadCaptured Optional pause hook after capturing head (for CrossingRead race test)
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, array<string, mixed>> $themeDefaultsByBlock
     * @param list<string> $supportedLocales
     * @param list<string> $domainAliases
     * @return array<string, mixed>
     */
    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        string $rawUri,
        string $requestHost = '',
        ?Closure $afterHeadCaptured = null,
        array $lockedValuesByInstance = [],
        array $themeDefaultsByBlock = [],
        ?string $siteAlias = null,
        array $supportedLocales = ['ru', 'en'],
        array $domainAliases = [],
        ?string $canonicalDomainOverride = null,
        ?int $pinnedGenerationOverride = null,
    ): array {
        $baseHeaders = ['Cache-Control' => 'private, no-store'];

        // 1. Normalize raw path (rejects //, %2F, %252F, control chars, dot segments with 400).
        try {
            $norm = CompileRoutes::normalizeRequestPath($rawUri);
        } catch (PublicationException $e) {
            return [
                'status' => $e->httpStatus,
                'code' => $e->errorCode,
                'headers' => $baseHeaders,
                'generation' => null,
                'html' => '',
            ];
        }

        $normalizedPath = $norm['normalized'];
        $locale = CompileRoutes::detectLocale($normalizedPath, $scope->locale, $supportedLocales);

        // 2. Capture active head ONCE from primary PostgreSQL (fail closed 503 on DB error).
        try {
            $head = $pinnedGenerationOverride !== null
                ? new \FlexCMS\Publication\Data\GenerationRef($scope->installationId, $scope->siteId, $pinnedGenerationOverride)
                : $this->generations->head($scope);
            $canonicalDomain = $canonicalDomainOverride ?? $this->resolveCanonicalDomain($scope);
        } catch (QueryException|PDOException) {
            return [
                'status' => 503,
                'code' => 'head_unverified',
                'headers' => $baseHeaders,
                'generation' => null,
                'html' => '',
            ];
        }

        if ($head->generation === null) {
            return [
                'status' => 404,
                'code' => 'not_published',
                'headers' => $baseHeaders,
                'generation' => null,
                'html' => '',
            ];
        }

        $pinnedGen = $head->generation;

        // Allow race tests (CrossingRead) to advance head to g42 after reader captured g41!
        if ($afterHeadCaptured !== null) {
            $afterHeadCaptured($pinnedGen);
        }

        // 3. Load immutable manifest & resolve route strictly inside $pinnedGen.
        try {
            $manifest = $this->generations->load($scope, $head);
            $route = $this->generations->resolveRoute($scope, $locale, $normalizedPath, $pinnedGen);
        } catch (QueryException|PDOException) {
            return [
                'status' => 503,
                'code' => 'head_unverified',
                'headers' => $baseHeaders,
                'generation' => null,
                'html' => '',
            ];
        }

        if ($manifest === null || $route === null) {
            return [
                'status' => 404,
                'code' => 'not_found',
                'headers' => $baseHeaders,
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'html' => '',
            ];
        }

        if ($route['kind'] === 'gone') {
            return [
                'status' => 410,
                'code' => 'gone',
                'headers' => $baseHeaders,
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'html' => '',
            ];
        }

        $hostLower = strtolower($requestHost);
        $canonicalLower = strtolower($canonicalDomain);
        $isAliasHost = $hostLower !== '' && $hostLower !== $canonicalLower && in_array($hostLower, array_map('strtolower', $domainAliases), true);

        if ($route['kind'] === 'redirect') {
            $targetPath = $route['canonical_path'] ?? '/';
            $location = 'https://'.$canonicalLower.CompileRoutes::encodeCanonicalPath($targetPath);

            return [
                'status' => 301,
                'code' => 'redirect',
                'location' => $location,
                'headers' => $baseHeaders + ['Location' => $location],
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'owner' => $route['owner'],
                'target' => $route['target'],
                'html' => '',
            ];
        }

        // Trailing slash, non-NFC form (e.g. /чаи%CC%86 -> /чай), or permitted domain alias -> single-hop 301!
        if ($norm['redirectNeeded'] || $isAliasHost) {
            $location = 'https://'.$canonicalLower.CompileRoutes::encodeCanonicalPath($normalizedPath);

            return [
                'status' => 301,
                'code' => 'canonical_redirect',
                'location' => $location,
                'headers' => $baseHeaders + ['Location' => $location],
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'owner' => $route['owner'],
                'target' => $route['target'],
                'html' => '',
            ];
        }

        $canonicalUrl = 'https://'.$canonicalLower.CompileRoutes::encodeCanonicalPath($normalizedPath);

        if ($route['owner'] !== 'cms.content') {
            return [
                'status' => 200,
                'code' => 'ok',
                'headers' => $baseHeaders,
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'owner' => $route['owner'],
                'target' => $route['target'],
                'canonical' => $canonicalUrl,
                'html' => '',
                'blocks' => [],
            ];
        }

        // 4. Read immutable CMS page & shared sections strictly from $manifest ($pinnedGen).
        $nodeId = $route['target'];
        $pageRevNum = $manifest->nodes[$nodeId][$locale] ?? null;
        if ($pageRevNum === null) {
            return [
                'status' => 404,
                'code' => 'not_found',
                'headers' => $baseHeaders,
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'html' => '',
            ];
        }

        $cacheKey = InMemoryPageCache::buildKey(
            scope: $scope,
            locale: $locale,
            generation: $pinnedGen,
            releaseDigest: hash('sha256', $manifest->release),
            themeDigest: hash('sha256', $manifest->theme),
            nodeId: $nodeId,
            representation: 'html',
            contractVersion: 1,
        );
        $cachedEntry = $this->cache->get($cacheKey);
        $cacheHit = $cachedEntry !== null && ($cachedEntry['generation'] ?? null) === $pinnedGen;

        $pageRev = $this->documentRows->read($scope, new RevisionKey(new DocumentKey($scope, $nodeId, $locale), (int) $pageRevNum));
        if (!$pageRev->body instanceof PageBody) {
            return [
                'status' => 404,
                'code' => 'not_found',
                'headers' => $baseHeaders,
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'html' => '',
            ];
        }

        $sharedSections = $this->loadPinnedSections($scope, $manifest, $locale);
        $grantsByFile = $this->indexManifestGrants($manifest);

        // 5. Resolve blocks, live grants/C10 restrictions, ExtensionGate, and render Blade HTML.
        $resolvedBlocks = [];
        $presentations = [];

        foreach ($pageRev->body->slots as $slotName => $slot) {
            foreach ($slot->placements as $placement) {
                $built = $this->resolvePlacement(
                    scope: $scope,
                    viewer: $viewer,
                    manifest: $manifest,
                    slotName: $slotName,
                    placement: $placement,
                    sharedSections: $sharedSections,
                    grantsByFile: $grantsByFile,
                    lockedByInstance: $lockedValuesByInstance,
                    themeDefaults: $themeDefaultsByBlock,
                );
                $resolvedBlocks[] = $built['dto'];
                $presentations[] = $built['presentation'];
            }
        }

        $renderScope = $siteAlias !== null ? new SiteContext($siteAlias) : $scope;
        $rendered = $this->renderPage->handle(
            $renderScope,
            new PagePresentation(
                pageId: $nodeId,
                theme: $manifest->theme,
                blocks: $presentations,
                registry: $this->registry,
            ),
            RenderMode::Public,
        );

        // Store only safe structure in generation-scoped cache (no personal data, no final access grants).
        if (!$cacheHit) {
            $this->cache->put($cacheKey, [
                'generation' => $pinnedGen,
                'manifestHash' => $manifest->manifestHash,
                'nodeId' => $nodeId,
                'locale' => $locale,
                'revision' => $pageRevNum,
                'normalizedPath' => $normalizedPath,
                'theme' => $manifest->theme,
                'release' => $manifest->release,
            ]);
        }

        return [
            'status' => 200,
            'code' => 'ok',
            'headers' => $baseHeaders,
            'generation' => $pinnedGen,
            'generationLabel' => 'g'.$pinnedGen,
            'manifestHash' => $manifest->manifestHash,
            'nodeId' => $nodeId,
            'locale' => $locale,
            'revision' => $pageRevNum,
            'revisionLabel' => $pageRev->key->label($pageRev->kind),
            'canonical' => $canonicalUrl,
            'seo' => $pageRev->body->seo,
            'release' => $manifest->release,
            'theme' => $manifest->theme,
            'assets' => [
                'styles' => $rendered->assets->styles,
                'scripts' => $rendered->assets->scripts,
            ],
            'pinnedManifestAssets' => $manifest->assets,
            'blocks' => $resolvedBlocks,
            'html' => $rendered->html,
            'cacheKey' => $cacheKey,
            'cacheHit' => $cacheHit,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $sharedSections
     * @param array<string, array<string, mixed>> $grantsByFile
     * @param array<string, array<string, mixed>> $lockedByInstance
     * @param array<string, array<string, mixed>> $themeDefaults
     * @return array{dto: array<string, mixed>, presentation: BlockPresentation}
     */
    private function resolvePlacement(
        SiteScope $scope,
        Viewer $viewer,
        Manifest $manifest,
        string $slotName,
        Placement $placement,
        array $sharedSections,
        array $grantsByFile,
        array $lockedByInstance,
        array $themeDefaults,
    ): array {
        $shared = $placement->preset !== null ? ($sharedSections[$placement->preset] ?? []) : [];
        $locked = $lockedByInstance[$placement->instance] ?? [];
        $theme = $themeDefaults[$placement->type] ?? ['limit' => 3];

        // Check extension fallback & live ExtensionGate (even on cache hit!).
        $variant = $placement->variant;
        $fallbackActive = false;
        foreach ($manifest->activeExtensions as $ext) {
            if (($ext['blockType'] ?? null) === $placement->type && is_string($ext['package'] ?? null)) {
                $pkg = $ext['package'];
                if (isset($manifest->fallbackPackages[$pkg])) {
                    $fallbackActive = true;
                } elseif ($this->extensionGate !== null) {
                    $decision = $this->extensionGate->forRender($scope, $pkg, (int) ($ext['grantVersion'] ?? 1));
                    if (!$decision['allowed'] || $decision['fallback']) {
                        $fallbackActive = true;
                    }
                }
            }
        }

        if ($placement->type === 'core.text-media') {
            $heading = (string) ($placement->overrides['heading'] ?? '');
            $text = (string) ($placement->overrides['text'] ?? '');
            $imageData = null;

            $rawImg = $placement->overrides['image'] ?? null;
            if (is_array($rawImg) && is_string($rawImg['fileRef'] ?? null)) {
                $fileRef = $rawImg['fileRef'];
                $grantEntry = $grantsByFile[$fileRef] ?? null;
                if ($grantEntry !== null && $this->isGrantLivePermitted($scope, $grantEntry)) {
                    $imageData = [
                        'src' => sprintf('/media/%s/v%d', $grantEntry['grantId'], (int) $grantEntry['version']),
                        'alt' => ($rawImg['decorative'] ?? false) ? '' : (string) ($rawImg['alt'] ?? ''),
                        'width' => (int) ($grantEntry['width'] ?? 0),
                        'height' => (int) ($grantEntry['height'] ?? 0),
                    ];
                }
            }

            $viewObj = (object) [
                'heading' => $heading,
                'text' => $text,
                'image' => $imageData !== null ? (object) $imageData : null,
            ];

            return [
                'dto' => [
                    'instance' => $placement->instance,
                    'type' => $placement->type,
                    'variant' => $variant ?? 'default',
                    'fallbackActive' => $fallbackActive,
                    'data' => [
                        'heading' => $heading,
                        'text' => $text,
                        'image' => $imageData,
                    ],
                ],
                'presentation' => new BlockPresentation(
                    instanceId: $placement->instance,
                    blockKey: $placement->type,
                    slot: $slotName,
                    variant: $variant,
                    viewData: $viewObj,
                ),
            ];
        }

        if ($placement->type === 'studio.pickup-points') {
            $limitRes = $this->resolveField->handle(
                'limit',
                [
                    'locked' => $locked,
                    'local' => $placement->overrides,
                    'shared' => $shared,
                    'theme' => $theme,
                    'schema' => ['limit' => 6],
                ],
                static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12,
            );
            $effectiveLimit = (int) ($limitRes['value'] ?? 6);
            $collection = (string) ($placement->overrides['collection'] ?? 'city');

            $items = [];
            $snapData = $manifest->snapshots[$collection] ?? null;
            if (is_array($snapData) && $this->listPickupPoints !== null) {
                $confirmed = $this->hydrateConfirmedSnapshot($scope, $manifest, $snapData);
                $pointList = $this->listPickupPoints->handle(
                    $scope,
                    $viewer,
                    new PointSelection(
                        cityId: (string) ($snapData['collection']['cityId'] ?? 'c1'),
                        limit: $effectiveLimit,
                        snapshot: $confirmed,
                    ),
                );
                $items = array_slice($pointList->items, 0, $effectiveLimit);
            }

            $viewItems = array_map(
                static fn (array $row): object => (object) [
                    'id' => (string) ($row['id'] ?? ''),
                    'title' => (string) ($row['title'] ?? ''),
                    'address' => isset($row['address']) ? (string) $row['address'] : null,
                    'district' => isset($row['district']) ? (string) $row['district'] : null,
                    'hoursText' => isset($row['hoursText']) ? (string) $row['hoursText'] : null,
                    'status' => (string) ($row['status'] ?? 'informational'),
                ],
                $items,
            );

            $viewObj = (object) [
                'label' => 'Пункты выдачи',
                'emptyText' => 'Пункты выдачи не найдены',
                'limit' => $effectiveLimit,
                'collection' => $collection,
                'items' => $viewItems,
                'fallbackActive' => $fallbackActive,
            ];

            return [
                'dto' => [
                    'instance' => $placement->instance,
                    'type' => $placement->type,
                    'variant' => $variant ?? 'default',
                    'preset' => $placement->preset,
                    'fallbackActive' => $fallbackActive,
                    'data' => [
                        'collection' => $collection,
                        'limit' => $effectiveLimit,
                        'limitSource' => $limitRes['source'] ?? 'schema',
                        'items' => $items,
                    ],
                ],
                'presentation' => new BlockPresentation(
                    instanceId: $placement->instance,
                    blockKey: $placement->type,
                    slot: $slotName,
                    variant: $variant,
                    viewData: $viewObj,
                ),
            ];
        }

        // Generic block fallback presentation.
        return [
            'dto' => [
                'instance' => $placement->instance,
                'type' => $placement->type,
                'variant' => $variant ?? 'default',
                'fallbackActive' => $fallbackActive,
                'data' => $placement->overrides,
            ],
            'presentation' => new BlockPresentation(
                instanceId: $placement->instance,
                blockKey: $placement->type,
                slot: $slotName,
                variant: $variant,
                viewData: (object) $placement->overrides,
            ),
        ];
    }

    /**
     * Re-checks live grant revocation, source revocation, ActiveGrantUses, and C10 RestrictionJournal
     * on every render (even on cache hit).
     *
     * @param array<string, mixed> $grantEntry
     */
    private function isGrantLivePermitted(SiteScope $scope, array $grantEntry): bool
    {
        $grantId = (string) ($grantEntry['grantId'] ?? '');
        $version = (int) ($grantEntry['version'] ?? 1);
        $fileRef = (string) ($grantEntry['fileRef'] ?? '');
        $useId = isset($grantEntry['useId']) ? (string) $grantEntry['useId'] : null;

        if ($grantId === '') {
            return false;
        }

        if (app()->bound(RestrictionJournal::class)) {
            if (!app(RestrictionJournal::class)->permits($scope, $fileRef, $useId)) {
                return false;
            }
        }

        if (app()->bound(ActiveGrantUses::class)) {
            if (!app(ActiveGrantUses::class)->contains($scope, new GrantRef($grantId, $version))) {
                return false;
            }
        }

        // Also check live mga_grants & mga_sources revocation columns directly.
        $row = DB::table('mga_grants as g')
            ->join('mga_sources as s', static function ($join): void {
                $join->on('s.installation_id', '=', 'g.installation_id')
                    ->on('s.site_id', '=', 'g.site_id')
                    ->on('s.file_ref', '=', 'g.file_ref');
            })
            ->where('g.installation_id', $scope->installationId)
            ->where('g.site_id', $scope->siteId)
            ->where('g.grant_id', $grantId)
            ->where('g.version', $version)
            ->first(['g.revoked_at as g_revoked', 'g.released_at as g_released', 's.revoked_at as s_revoked', 's.publish_allowed']);

        if ($row === null || $row->g_revoked !== null || $row->g_released !== null || $row->s_revoked !== null || !$row->publish_allowed) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadPinnedSections(SiteScope $scope, Manifest $manifest, string $locale): array
    {
        $out = [];
        foreach ($manifest->nodes as $nodeId => $locales) {
            if (!isset($locales[$locale])) {
                continue;
            }
            $node = $this->documentRows->findNode($scope, (string) $nodeId);
            if ($node === null || $node['kind']->value !== 'section') {
                continue;
            }
            $rev = $this->documentRows->read($scope, new RevisionKey(new DocumentKey($scope, (string) $nodeId, $locale), (int) $locales[$locale]));
            if ($rev->body instanceof SectionBody) {
                $out[(string) $nodeId] = $rev->body->values;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function indexManifestGrants(Manifest $manifest): array
    {
        $out = [];
        foreach ($manifest->grants as $g) {
            if (is_string($g['fileRef'] ?? null)) {
                $out[$g['fileRef']] = $g;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $snapData */
    private function hydrateConfirmedSnapshot(SiteScope $scope, Manifest $manifest, array $snapData): ConfirmedSnapshot
    {
        $col = is_array($snapData['collection'] ?? null) ? $snapData['collection'] : [];
        $key = new CollectionKey(
            cityId: (string) ($col['cityId'] ?? 'c1'),
            limit: (int) ($col['limit'] ?? 12),
            afterId: isset($col['afterId']) && is_string($col['afterId']) ? $col['afterId'] : null,
            schemaVersion: (int) ($snapData['schemaVersion'] ?? 1),
        );
        $city = is_array($snapData['city'] ?? null) ? [
            'id' => (string) $snapData['city']['id'],
            'title' => (string) $snapData['city']['title'],
            'version' => (int) $snapData['city']['version'],
        ] : null;
        $items = array_values(is_array($snapData['items'] ?? null) ? $snapData['items'] : []);
        // Recompute canonical digest over the manifest-verified hydrated payload (PG jsonb reorders object keys).
        $digest = RecordSnapshot::computeDigest($scope, $key, $city, $items);

        $revLabel = (string) ($snapData['revision'] ?? 'r7');
        if (strtolower(trim($revLabel)) === 'draft' || trim($revLabel) === '') {
            $revLabel = 'r'.$manifest->generation;
        }

        return new ConfirmedSnapshot(
            revision: $revLabel,
            generation: 'g'.$manifest->generation,
            confirmedBy: 'flexcms/publication',
            installationId: (string) ($snapData['installationId'] ?? $scope->installationId),
            siteId: (string) ($snapData['siteId'] ?? $scope->siteId),
            locale: (string) ($snapData['locale'] ?? $scope->locale),
            schemaVersion: (int) ($snapData['schemaVersion'] ?? 1),
            collectionKey: $key,
            city: $city,
            items: $items,
            sourceDigest: $digest,
        );
    }

    private function resolveCanonicalDomain(SiteScope $scope): string
    {
        $row = DB::table('sit_sites')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->first(['canonical_domain']);

        return ($row !== null && is_string($row->canonical_domain) && $row->canonical_domain !== '')
            ? $row->canonical_domain
            : 'site.test';
    }
}
