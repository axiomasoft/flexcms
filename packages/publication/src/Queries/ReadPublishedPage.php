<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\InMemoryPageCache;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\Internal\SnapshotNormalizer;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Studio\Pickup\Queries\ConfirmedSnapshot;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointSelection;

/**
 * Single-head public page reader (PHP + full Blade HTML document) for M3 (C4/C5/J2/J3/J4):
 * - Validates bound SiteScope, Viewer, and active site/module context on entry (T11-R1-04).
 * - Captures pub_heads ONCE per request and holds immutable manifest, pinned release bundle, and revisions
 *   for the entire response (T11-R1-05, T11-R1-08).
 * - Uses placement-bound grants (T11-R1-01) with fail-closed RestrictionJournal (T11-R1-02) without re-querying pub_heads (T11-R1-05).
 * - Verifies snapshot content against stored sourceDigest without silently recomputing (T11-R1-07).
 * - Computes effective values via EffectiveValuesResolver matching CompareImpact (T11-R1-09).
 * - Renders full HTML5 document with canonical, SEO metadata, pinned CSS assets, and pinned menu links (T11-R1-13).
 * - Replaces disabled extension placements with host fallback BEFORE invoking extension providers (T11-R1-15).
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
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
        private readonly ?ReleaseStore $releaseStore = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        string $rawUri,
        string $requestHost = '',
    ): array {
        // 0. Validate active bound SiteScope, Viewer, site status, and operation (T11-R1-04).
        $this->authorizer->assertPublicReadContext($scope, $viewer);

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

        // 2. Capture active head ONCE from primary PostgreSQL (fail closed 503 on DB error).
        try {
            $head = $this->generations->head($scope);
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

        // 3. Load immutable manifest & resolve route strictly inside $pinnedGen using shared locale config (T11-R1-12).
        try {
            $manifest = $this->generations->load($scope, $head);
            if ($manifest === null) {
                return [
                    'status' => 404,
                    'code' => 'not_found',
                    'headers' => $baseHeaders,
                    'generation' => $pinnedGen,
                    'generationLabel' => 'g'.$pinnedGen,
                    'html' => '',
                ];
            }
            $supportedLocales = $manifest->supportedLocales !== [] ? $manifest->supportedLocales : ['ru', 'en'];
            $locale = CompileRoutes::detectLocale($normalizedPath, $scope->locale, $supportedLocales);
            $route = $this->generations->resolveRoute($scope, $locale, $normalizedPath, $pinnedGen);
            $canonicalDomain = $manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : $this->resolveCanonicalDomain($scope);
            $domainAliases = $this->resolveDomainAliases($scope, $manifest, $canonicalDomain);
        } catch (QueryException|PDOException) {
            return [
                'status' => 503,
                'code' => 'head_unverified',
                'headers' => $baseHeaders,
                'generation' => null,
                'html' => '',
            ];
        }

        if ($route === null) {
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
        $isAliasHost = $hostLower !== '' && $hostLower !== $canonicalLower && in_array($hostLower, $domainAliases, true);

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

        // 4. Resolve pinned BlockRegistry for $manifest->release (T11-R1-08).
        $pinnedRegistry = $this->resolveRelease($manifest->release);
        if ($pinnedRegistry === null) {
            return [
                'status' => 503,
                'code' => 'release_unavailable',
                'headers' => $baseHeaders,
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'html' => '',
            ];
        }
        $expectedChecksum = $manifest->assets['registryChecksum'] ?? null;
        if (is_string($expectedChecksum) && $expectedChecksum !== '' && !hash_equals($expectedChecksum, $pinnedRegistry->checksum)) {
            return [
                'status' => 503,
                'code' => 'release_checksum_mismatch',
                'headers' => $baseHeaders,
                'generation' => $pinnedGen,
                'generationLabel' => 'g'.$pinnedGen,
                'html' => '',
            ];
        }

        // 5. Read immutable CMS page, inherited shared sections, & published menus strictly from $manifest ($pinnedGen).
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

        $releaseDigest = is_string($manifest->assets['releaseDigest'] ?? null)
            ? $manifest->assets['releaseDigest']
            : hash('sha256', $manifest->release);
        $themeDigest = is_string($manifest->assets['themeDigest'] ?? null)
            ? $manifest->assets['themeDigest']
            : hash('sha256', $manifest->theme);

        $cacheKey = InMemoryPageCache::buildKey(
            scope: $scope,
            locale: $locale,
            generation: $pinnedGen,
            releaseDigest: $releaseDigest,
            themeDigest: $themeDigest,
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

        $resolvedSections = $this->loadPinnedResolvedSections($scope, $manifest, $locale);
        $grantsByPlacement = $this->indexManifestGrantsByPlacement($manifest);
        $lockedByInstance = $manifest->lockedValues;
        $themeDefaults = $manifest->themeDefaults !== []
            ? $manifest->themeDefaults
            : EffectiveValuesResolver::resolveThemeDefaults($pinnedRegistry, $manifest->theme);

        // 6. Resolve blocks, placement-bound grants (pinned manifest + live C10), ExtensionGate/fallback, and render Blade HTML.
        $resolvedBlocks = [];
        $presentations = [];

        foreach ($pageRev->body->slots as $slotName => $slot) {
            foreach ($slot->placements as $placement) {
                $built = $this->resolvePlacement(
                    scope: $scope,
                    viewer: $viewer,
                    manifest: $manifest,
                    nodeId: $nodeId,
                    locale: $locale,
                    slotName: $slotName,
                    placement: $placement,
                    resolvedSections: $resolvedSections,
                    grantsByPlacement: $grantsByPlacement,
                    lockedByInstance: $lockedByInstance,
                    themeDefaults: $themeDefaults,
                );
                $resolvedBlocks[] = $built['dto'];
                $presentations[] = $built['presentation'];
            }
        }

        $rendered = $this->renderPage->handle(
            $scope,
            new PagePresentation(
                pageId: $nodeId,
                theme: $manifest->theme,
                blocks: $presentations,
                registry: $pinnedRegistry,
            ),
            RenderMode::Public,
        );

        // 7. Build pinned navigation menu from the SAME generation manifest & route map (T11-R1-13).
        $menuLinks = $this->buildPinnedMenus($scope, $manifest, $locale);

        // 8. Assemble full HTML5 document with canonical, SEO metadata, pinned CSS assets, and navigation (T11-R1-13).
        $fullHtml = $this->assembleHtmlDocument(
            locale: $locale,
            canonicalUrl: $canonicalUrl,
            seo: $pageRev->body->seo,
            styles: $rendered->assets->styles,
            menuLinks: $menuLinks,
            mainFragmentsHtml: $rendered->html,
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
            'menu' => $menuLinks,
            'release' => $manifest->release,
            'theme' => $manifest->theme,
            'assets' => [
                'styles' => $rendered->assets->styles,
                'scripts' => $rendered->assets->scripts,
            ],
            'pinnedManifestAssets' => $manifest->assets,
            'blocks' => $resolvedBlocks,
            'fragmentsHtml' => $rendered->html,
            'html' => $fullHtml,
            'cacheKey' => $cacheKey,
            'cacheHit' => $cacheHit,
        ];
    }

    /**
     * @param array<string, array{values: array<string, mixed>, ancestors: list<string>}> $resolvedSections
     * @param array<string, array<string, mixed>> $grantsByPlacement
     * @param array<string, array<string, mixed>> $lockedByInstance
     * @param array<string, array<string, mixed>> $themeDefaults
     * @return array{dto: array<string, mixed>, presentation: BlockPresentation}
     */
    private function resolvePlacement(
        SiteScope $scope,
        Viewer $viewer,
        Manifest $manifest,
        string $nodeId,
        string $locale,
        string $slotName,
        Placement $placement,
        array $resolvedSections,
        array $grantsByPlacement,
        array $lockedByInstance,
        array $themeDefaults,
    ): array {
        $shared = ($placement->preset !== null && isset($resolvedSections[$placement->preset]))
            ? $resolvedSections[$placement->preset]['values']
            : [];
        $locked = $lockedByInstance[$placement->instance] ?? [];
        $theme = $themeDefaults[$placement->type] ?? [];

        // Check extension fallback & live ExtensionGate BEFORE calling any extension data provider (T11-R1-15)!
        $variant = $placement->variant;
        $fallbackActive = false;
        $fallbackPackage = null;
        $fallbackVariant = 'host_fallback';
        foreach ($manifest->activeExtensions as $ext) {
            if (($ext['blockType'] ?? null) === $placement->type && is_string($ext['package'] ?? null)) {
                $pkg = $ext['package'];
                if (isset($manifest->fallbackPackages[$pkg])) {
                    $fallbackActive = true;
                    $fallbackPackage = $pkg;
                    $fallbackVariant = (string) $manifest->fallbackPackages[$pkg];
                } elseif ($this->extensionGate !== null) {
                    $decision = $this->extensionGate->forRender($scope, $pkg, (int) ($ext['grantVersion'] ?? 1));
                    if (!$decision['allowed'] || $decision['fallback']) {
                        $fallbackActive = true;
                        $fallbackPackage = $pkg;
                        $fallbackVariant = 'host_fallback';
                    }
                }
            }
        }

        // T11-R1-15: Replace disabled extension placement with independent host view BEFORE extension data loading!
        if ($fallbackActive) {
            $fallbackHeading = 'Раздел временно недоступен';
            $fallbackText = 'Содержимое дополнения временно скрыто.';
            $viewObj = (object) [
                'heading' => $fallbackHeading,
                'text' => $fallbackText,
                'image' => null,
            ];

            return [
                'dto' => [
                    'instance' => $placement->instance,
                    'type' => $placement->type,
                    'renderedBlockKey' => 'core.text-media',
                    'variant' => $fallbackVariant,
                    'preset' => $placement->preset,
                    'fallbackActive' => true,
                    'fallbackPackage' => $fallbackPackage,
                    'data' => [
                        'fallback' => true,
                        'package' => $fallbackPackage,
                        'heading' => $fallbackHeading,
                        'text' => $fallbackText,
                        'items' => [],
                    ],
                ],
                'presentation' => new BlockPresentation(
                    instanceId: $placement->instance,
                    blockKey: 'core.text-media',
                    slot: $slotName,
                    variant: 'default',
                    viewData: $viewObj,
                ),
            ];
        }

        if ($placement->type === 'core.text-media') {
            $heading = (string) ($placement->overrides['heading'] ?? '');
            $text = (string) ($placement->overrides['text'] ?? '');
            $imageData = null;

            $rawImg = $placement->overrides['image'] ?? null;
            if (is_array($rawImg) && is_string($rawImg['fileRef'] ?? null)) {
                $fileRef = $rawImg['fileRef'];
                $locHash = hash('sha256', json_encode([$placement->instance, 'image'], JSON_THROW_ON_ERROR));
                $placementKey = "{$locale}|{$nodeId}|{$locHash}";
                $grantEntry = $grantsByPlacement[$placementKey] ?? null;

                if (
                    $grantEntry !== null
                    && ($grantEntry['fileRef'] ?? null) === $fileRef
                    && $this->isGrantLivePermitted($scope, $manifest, $grantEntry)
                ) {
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
                    'fallbackActive' => false,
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
            // T11-R1-09: Use the EXACT same EffectiveValuesResolver as CompareImpact!
            $limitRes = EffectiveValuesResolver::resolveFieldValue(
                resolveField: $this->resolveField,
                blockType: $placement->type,
                field: 'limit',
                localOverrides: $placement->overrides,
                sharedValues: $shared,
                lockedValues: $locked,
                themeDefaults: $theme,
                accepts: static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12,
            );
            $effectiveLimit = (int) ($limitRes['value'] ?? 6);
            $collection = (string) ($placement->overrides['collection'] ?? 'city');

            $items = [];
            $snapData = $manifest->snapshots[$collection] ?? null;
            if (is_array($snapData) && $this->listPickupPoints !== null) {
                $confirmed = $this->hydrateConfirmedSnapshot($scope, $manifest, $collection, $snapData);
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
            ];

            return [
                'dto' => [
                    'instance' => $placement->instance,
                    'type' => $placement->type,
                    'variant' => $variant ?? 'default',
                    'preset' => $placement->preset,
                    'fallbackActive' => false,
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
                'fallbackActive' => false,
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
     * Checks grant inclusion strictly in the ALREADY-PINNED manifest (never re-reading pub_heads, T11-R1-05)
     * and enforces fail-closed RestrictionJournal (T11-R1-02) + live T10 revocation/release columns.
     *
     * @param array<string, mixed> $grantEntry
     */
    private function isGrantLivePermitted(SiteScope $scope, Manifest $manifest, array $grantEntry): bool
    {
        $grantId = (string) ($grantEntry['grantId'] ?? '');
        $version = (int) ($grantEntry['version'] ?? 1);
        $fileRef = (string) ($grantEntry['fileRef'] ?? '');
        $useId = isset($grantEntry['useId']) ? (string) $grantEntry['useId'] : null;
        $locationHash = (string) ($grantEntry['locationHash'] ?? '');

        if ($grantId === '' || $fileRef === '' || $locationHash === '') {
            return false;
        }

        // 1. Confirm membership in the ALREADY-PINNED generation manifest (NO second pub_heads query! T11-R1-05).
        $inPinnedManifest = false;
        foreach ($manifest->grants as $mg) {
            if (
                ($mg['grantId'] ?? null) === $grantId
                && (int) ($mg['version'] ?? 0) === $version
                && ($mg['locationHash'] ?? null) === $locationHash
                && ($mg['fileRef'] ?? null) === $fileRef
            ) {
                $inPinnedManifest = true;
                break;
            }
        }
        if (!$inPinnedManifest) {
            return false;
        }

        // 2. Fail-closed C10 RestrictionJournal check (T11-R1-02).
        if (!app()->bound(RestrictionJournal::class)) {
            return false;
        }
        try {
            if (!app(RestrictionJournal::class)->permits($scope, $fileRef, $useId)) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        // 3. Check live T10 mga_grants & mga_sources revocation / release / profile / source_version columns.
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
            ->first([
                'g.revoked_at as g_revoked',
                'g.released_at as g_released',
                'g.source_version as g_source_version',
                'g.conversion_ref as g_conversion_ref',
                'g.profile as g_profile',
                's.revoked_at as s_revoked',
                's.publish_allowed',
                's.source_version as s_source_version',
                's.conversion_ref as s_conversion_ref',
            ]);

        if (
            $row === null
            || $row->g_revoked !== null
            || $row->g_released !== null
            || $row->s_revoked !== null
            || !$row->publish_allowed
            || (int) $row->g_source_version !== (int) $row->s_source_version
            || (string) $row->g_conversion_ref !== (string) $row->s_conversion_ref
            || (string) $row->g_profile !== Grants::PROFILE
        ) {
            return false;
        }

        return true;
    }

    /**
     * Loads ALL pinned shared sections for $locale and resolves full preset inheritance chains (T11-R1-09).
     *
     * @return array<string, array{values: array<string, mixed>, ancestors: list<string>}>
     */
    private function loadPinnedResolvedSections(SiteScope $scope, Manifest $manifest, string $locale): array
    {
        $rawSections = [];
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
                $rawSections[(string) $nodeId] = $rev->body->values;
            }
        }

        return EffectiveValuesResolver::resolveSectionsForLocale($rawSections);
    }

    /**
     * Indexes manifest grants strictly by placement identity "{locale}|{nodeId}|{locationHash}" (T11-R1-01).
     *
     * @return array<string, array<string, mixed>>
     */
    private function indexManifestGrantsByPlacement(Manifest $manifest): array
    {
        $out = [];
        foreach ($manifest->grants as $g) {
            $loc = (string) ($g['locale'] ?? $manifest->locale);
            $nodeId = (string) ($g['nodeId'] ?? '');
            $locHash = (string) ($g['locationHash'] ?? '');
            if ($nodeId !== '' && $locHash !== '') {
                $out["{$loc}|{$nodeId}|{$locHash}"] = $g;
            }
        }

        return $out;
    }

    /**
     * Hydrates a ConfirmedSnapshot strictly verifying stored sourceDigest against normalized payload (T11-R1-07).
     *
     * @param array<string, mixed> $snapData
     */
    private function hydrateConfirmedSnapshot(SiteScope $scope, Manifest $manifest, string $collection, array $snapData): ConfirmedSnapshot
    {
        $verified = SnapshotNormalizer::verifyAndNormalize($scope, $snapData, $collection);

        $revLabel = $verified['revision'];
        if (strtolower(trim($revLabel)) === 'draft' || trim($revLabel) === '') {
            $revLabel = 'r'.$manifest->generation;
        }

        return new ConfirmedSnapshot(
            revision: $revLabel,
            generation: 'g'.$manifest->generation,
            confirmedBy: 'flexcms/publication',
            installationId: $scope->installationId,
            siteId: $scope->siteId,
            locale: $scope->locale,
            schemaVersion: $verified['schemaVersion'],
            collectionKey: $verified['collectionKey'],
            city: $verified['city'],
            items: $verified['items'],
            sourceDigest: $verified['sourceDigest'],
        );
    }

    /**
     * Resolves published menu items strictly from the SAME pinned generation manifest & route map (T11-R1-13).
     *
     * @return list<array{menuId: string, label: string, href: string, targetNodeId: ?string}>
     */
    private function buildPinnedMenus(SiteScope $scope, Manifest $manifest, string $locale): array
    {
        $canonicalPathByNode = [];
        foreach ($manifest->routes as $route) {
            if ($route->kind === 'canonical' && $route->owner === 'cms.content' && $route->locale === $locale) {
                $canonicalPathByNode[$route->target] = CompileRoutes::encodeCanonicalPath($route->normalizedPath);
            }
        }

        $links = [];
        $nodeIds = array_keys($manifest->nodes);
        sort($nodeIds, SORT_STRING);
        foreach ($nodeIds as $nodeId) {
            if (!isset($manifest->nodes[$nodeId][$locale])) {
                continue;
            }
            $node = $this->documentRows->findNode($scope, (string) $nodeId);
            if ($node === null || $node['kind']->value !== 'menu') {
                continue;
            }
            $rev = $this->documentRows->read(
                $scope,
                new RevisionKey(new DocumentKey($scope, (string) $nodeId, $locale), (int) $manifest->nodes[$nodeId][$locale]),
            );
            if (!$rev->body instanceof MenuBody) {
                continue;
            }
            foreach ($rev->body->items as $item) {
                $href = $item->targetNodeId !== null
                    ? ($canonicalPathByNode[$item->targetNodeId] ?? null)
                    : $item->externalUrl;
                if ($href === null || $href === '') {
                    continue;
                }
                $links[] = [
                    'menuId' => (string) $nodeId,
                    'label' => $item->label,
                    'href' => $href,
                    'targetNodeId' => $item->targetNodeId,
                ];
            }
        }

        return $links;
    }

    /**
     * Assembles a full HTML5 document with canonical link, SEO metadata, pinned CSS assets, and navigation (T11-R1-13).
     *
     * @param array<string, mixed> $seo
     * @param list<array<string, mixed>|string> $styles
     * @param list<array{menuId: string, label: string, href: string, targetNodeId: ?string}> $menuLinks
     */
    private function assembleHtmlDocument(
        string $locale,
        string $canonicalUrl,
        array $seo,
        array $styles,
        array $menuLinks,
        string $mainFragmentsHtml,
    ): string {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $title = is_string($seo['title'] ?? null) ? $seo['title'] : '';
        $description = is_string($seo['description'] ?? null) ? $seo['description'] : null;
        $indexable = !array_key_exists('index', $seo) || (bool) $seo['index'];
        $robots = $indexable ? 'index, follow' : 'noindex, nofollow';

        $headLines = [
            '<meta charset="utf-8">',
            '<title>'.$e($title).'</title>',
        ];
        if ($description !== null && $description !== '') {
            $headLines[] = '<meta name="description" content="'.$e($description).'">';
        }
        $headLines[] = '<meta name="robots" content="'.$robots.'">';
        $headLines[] = '<link rel="canonical" href="'.$e($canonicalUrl).'">';
        foreach ($styles as $style) {
            $href = is_array($style) ? (string) ($style['publicPath'] ?? '') : (string) $style;
            if ($href !== '') {
                $headLines[] = '<link rel="stylesheet" href="'.$e($href).'">';
            }
        }

        $navHtml = '';
        if ($menuLinks !== []) {
            $items = [];
            foreach ($menuLinks as $link) {
                $items[] = '<li><a href="'.$e($link['href']).'">'.$e($link['label']).'</a></li>';
            }
            $navHtml = '<header><nav aria-label="Site navigation"><ul>'.implode('', $items).'</ul></nav></header>';
        }

        return "<!DOCTYPE html>\n"
            .'<html lang="'.$e($locale)."\">\n"
            ."<head>\n    ".implode("\n    ", $headLines)."\n</head>\n"
            ."<body>\n"
            .($navHtml !== '' ? $navHtml."\n" : '')
            ."<main>\n".$mainFragmentsHtml."\n</main>\n"
            ."</body>\n"
            ."</html>";
    }

    private function resolveRelease(string $releaseId): ?BlockRegistry
    {
        $store = $this->releaseStore ?? (app()->bound(ReleaseStore::class) ? app(ReleaseStore::class) : null);
        if ($store !== null) {
            $found = $store->find($releaseId, $this->registry);
            if ($found !== null) {
                return $found;
            }
        }

        return $this->registry->releaseId === $releaseId ? $this->registry : null;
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

    /** @return list<string> */
    private function resolveDomainAliases(SiteScope $scope, Manifest $manifest, string $canonicalDomain): array
    {
        $canonicalLower = strtolower($canonicalDomain);
        $dbHosts = DB::table('sit_domains')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->pluck('host')
            ->all();

        $all = [...$manifest->domainAliases];
        foreach ($dbHosts as $h) {
            if (is_string($h)) {
                $all[] = $h;
            }
        }

        $aliases = [];
        foreach ($all as $h) {
            $lower = strtolower($h);
            if ($lower !== '' && $lower !== $canonicalLower) {
                $aliases[] = $lower;
            }
        }

        return array_values(array_unique($aliases));
    }
}
