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
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\InMemoryPageCache;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\QueryException;
use PDOException;
use Studio\Pickup\Queries\ListPickupPoints;

/**
 * Single-head public page query (C2/C4/C5/C6/T13):
 * - Validates bound SiteScope, Viewer, and active site/module context on entry.
 * - Captures pub_heads ONCE per request and holds immutable manifest, release, and revisions.
 * - Evaluates visibility, ExtensionGate/fallback, media RestrictionJournal, and FieldPolicy
 *   on EVERY request (including warm structural cache hits).
 * - Batches entity reference loads per request via CollectPageReferences (zero N+1 SQL, zero internal HTTP).
 */
final class ResolvePage
{
    public function __construct(
        private readonly GenerationRows $generations,
        private readonly DocumentRows $documentRows,
        private readonly BlockRegistry $registry,
        private readonly PageCache $cache,
        private readonly ResolveField $resolveField = new ResolveField(),
        private readonly ?ListPickupPoints $listPickupPoints = null,
        private readonly ?ExtensionGate $extensionGate = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
        private readonly ?ReleaseStore $releaseStore = null,
        private readonly ?CollectPageReferences $collectReferences = null,
        private readonly ?FieldPolicy $fieldPolicy = null,
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, PageRequest $request): PageView
    {
        $this->authorizer->assertPublicReadContext($scope, $viewer);

        $baseHeaders = ['Cache-Control' => 'private, no-store'];

        try {
            $norm = CompileRoutes::normalizeRequestPath($request->rawUri);
        } catch (PublicationException $e) {
            return new PageView(
                status: $e->httpStatus,
                code: $e->errorCode,
                headers: $baseHeaders,
            );
        }

        $normalizedPath = $norm['normalized'];

        try {
            $head = $this->generations->head($scope);
        } catch (QueryException|PDOException) {
            return new PageView(
                status: 503,
                code: 'head_unverified',
                headers: $baseHeaders,
            );
        }

        if ($head->generation === null) {
            return new PageView(
                status: 404,
                code: 'not_published',
                headers: $baseHeaders,
            );
        }

        $pinnedGen = $head->generation;

        try {
            $manifest = $this->generations->load($scope, $head);
            if ($manifest === null) {
                return new PageView(
                    status: 404,
                    code: 'not_found',
                    headers: $baseHeaders,
                    generation: $pinnedGen,
                    generationLabel: 'g'.$pinnedGen,
                );
            }
            $supportedLocales = $manifest->supportedLocales !== [] ? $manifest->supportedLocales : ['ru', 'en'];
            $locale = CompileRoutes::detectLocale($normalizedPath, $scope->locale, $supportedLocales);
            $route = $this->generations->resolveRoute($scope, $locale, $normalizedPath, $pinnedGen);
            $canonicalDomain = $manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : $this->resolveCanonicalDomain($scope);
            $domainAliases = $this->resolveDomainAliases($scope, $manifest, $canonicalDomain);
        } catch (QueryException|PDOException) {
            return new PageView(
                status: 503,
                code: 'head_unverified',
                headers: $baseHeaders,
            );
        }

        if ($route === null) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        if ($route['kind'] === 'gone') {
            return new PageView(
                status: 410,
                code: 'gone',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $hostLower = strtolower($request->requestHost);
        $canonicalLower = strtolower($canonicalDomain);
        $isAliasHost = $hostLower !== '' && $hostLower !== $canonicalLower && in_array($hostLower, $domainAliases, true);

        if ($route['kind'] === 'redirect') {
            $targetPath = $route['canonical_path'] ?? '/';
            $location = 'https://'.$canonicalLower.CompileRoutes::encodeCanonicalPath($targetPath);

            return new PageView(
                status: 301,
                code: 'redirect',
                headers: $baseHeaders + ['Location' => $location],
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
                owner: $route['owner'],
                target: $route['target'],
                location: $location,
            );
        }

        if ($norm['redirectNeeded'] || $isAliasHost) {
            $location = 'https://'.$canonicalLower.CompileRoutes::encodeCanonicalPath($normalizedPath);

            return new PageView(
                status: 301,
                code: 'canonical_redirect',
                headers: $baseHeaders + ['Location' => $location],
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
                owner: $route['owner'],
                target: $route['target'],
                location: $location,
            );
        }

        $canonicalPath = CompileRoutes::encodeCanonicalPath($normalizedPath);
        $canonicalUrl = 'https://'.$canonicalLower.$canonicalPath;

        if ($route['owner'] !== 'cms.content') {
            return new PageView(
                status: 200,
                code: 'ok',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
                owner: $route['owner'],
                target: $route['target'],
                canonical: $canonicalUrl,
                canonicalPath: $canonicalPath,
            );
        }

        $pinnedRegistry = $this->resolveRelease($manifest->release);
        if ($pinnedRegistry === null) {
            return new PageView(
                status: 503,
                code: 'release_unavailable',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $expectedChecksum = $manifest->assets['registryChecksum'] ?? null;
        if (is_string($expectedChecksum) && $expectedChecksum !== '' && !hash_equals($expectedChecksum, $pinnedRegistry->checksum)) {
            return new PageView(
                status: 503,
                code: 'release_checksum_mismatch',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $nodeId = $route['target'];
        $pageRevNum = $manifest->nodes[$nodeId][$locale] ?? null;
        if ($pageRevNum === null) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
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
            representation: $request->representation !== '' ? $request->representation : 'page_v1',
            contractVersion: 1,
        );
        $cachedEntry = $this->cache->get($cacheKey);
        $cacheHit = $cachedEntry !== null && ($cachedEntry['generation'] ?? null) === $pinnedGen;

        $pageRev = $this->documentRows->read($scope, new RevisionKey(new DocumentKey($scope, $nodeId, $locale), (int) $pageRevNum));
        if (!$pageRev->body instanceof PageBody) {
            return new PageView(
                status: 404,
                code: 'not_found',
                headers: $baseHeaders,
                generation: $pinnedGen,
                generationLabel: 'g'.$pinnedGen,
            );
        }

        $resolvedSections = $this->loadPinnedResolvedSections($scope, $manifest, $locale);
        $grantsByPlacement = $this->indexManifestGrantsByPlacement($manifest);
        $lockedByInstance = $manifest->lockedValues;
        $themeDefaults = $manifest->themeDefaults !== []
            ? $manifest->themeDefaults
            : EffectiveValuesResolver::resolveThemeDefaults($pinnedRegistry, $manifest->theme);

        // Evaluate live FieldPolicy on EVERY request (even on warm structural cache hits!).
        $pickupClosedFields = $this->fieldPolicy?->closedFields($scope, $viewer, 'studio.pickup-points') ?? [];
        $policyVersion = $this->fieldPolicy?->policyVersion($scope, $viewer) ?? 'v1';

        // Pass 1: Walk visible placements in document order, check ExtensionGate BEFORE data planning.
        $orderedEntries = [];
        $referenceInputs = [];

        foreach ($pageRev->body->slots as $slotName => $slot) {
            foreach ($this->flattenPlacements($slot->placements, $pinnedRegistry) as $placement) {
                $shared = ($placement->preset !== null && isset($resolvedSections[$placement->preset]))
                    ? $resolvedSections[$placement->preset]['values']
                    : [];
                $locked = $lockedByInstance[$placement->instance] ?? [];
                $theme = $themeDefaults[$placement->type] ?? [];

                $fallback = $this->evaluateExtensionFallback($scope, $manifest, $placement);
                $isRequired = (bool) ($placement->origin['required'] ?? false);

                if ($fallback['active']) {
                    if ($isRequired) {
                        throw new PublicationException('retry_later', 503, "Required extension block '{$placement->instance}' is disabled.");
                    }
                    $orderedEntries[] = [
                        'kind' => 'fallback',
                        'slot' => $slotName,
                        'placement' => $placement,
                        'fallbackPackage' => $fallback['package'],
                        'fallbackVariant' => $fallback['variant'],
                    ];

                    continue;
                }

                if ($placement->type === 'studio.pickup-points') {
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
                    $afterId = is_string($placement->overrides['afterId'] ?? null) ? $placement->overrides['afterId'] : null;

                    $snapData = $manifest->snapshots[$collection] ?? null;
                    $snapSchemaVer = is_array($snapData) ? (int) ($snapData['schemaVersion'] ?? 1) : 1;
                    $snapDigest = is_array($snapData) ? (string) ($snapData['sourceDigest'] ?? '') : '';

                    $allowedFields = ['id', 'title', 'address'];
                    if ($snapSchemaVer >= 2) {
                        $allowedFields[] = 'district';
                    }

                    $referenceInputs[] = [
                        'instance' => $placement->instance,
                        'type' => $placement->type,
                        'source' => "studio.pickup-points:{$collection}",
                        'sourceVersion' => "v{$snapSchemaVer}:{$snapDigest}",
                        'entityPrefix' => 'point',
                        'collection' => $collection,
                        'limit' => $effectiveLimit,
                        'afterId' => $afterId,
                        'visible' => true,
                        'fallbackActive' => false,
                        'required' => $isRequired,
                        'policyVersion' => $policyVersion,
                        'allowedFields' => $allowedFields,
                        'closedFields' => $pickupClosedFields,
                        'requiredFields' => ['id', 'title', 'address'],
                    ];

                    $orderedEntries[] = [
                        'kind' => 'pickup',
                        'slot' => $slotName,
                        'placement' => $placement,
                        'collection' => $collection,
                        'limit' => $effectiveLimit,
                        'limitSource' => $limitRes['source'] ?? 'schema',
                        'required' => $isRequired,
                    ];

                    continue;
                }

                $formData = null;
                if ($placement->type === 'forms.contact') {
                    $heading = EffectiveValuesResolver::resolveFieldValue(
                        $this->resolveField, $placement->type, 'heading', $placement->overrides,
                        $shared, $locked, $theme,
                    );
                    $formData = ['heading' => $heading['value']];
                }

                $kind = in_array($placement->type, ['core.text-media', 'core.image'], true) ? 'image-block' : 'generic';

                $orderedEntries[] = [
                    'kind' => $kind,
                    'slot' => $slotName,
                    'placement' => $placement,
                    'required' => $isRequired,
                    'formData' => $formData,
                    'resolvedData' => $kind === 'generic'
                        ? $this->resolveRegisteredBlockData($placement, $pinnedRegistry, $shared, $locked, $theme)
                        : null,
                ];
            }
        }

        // Pass 2: Execute batched reference collection (1 provider call per distinct read group).
        $collected = ['placements' => [], 'entities' => []];
        if ($referenceInputs !== []) {
            $collector = $this->collectReferences ?? new CollectPageReferences($this->listPickupPoints);
            $collected = $collector->collect($scope, $viewer, $manifest, $referenceInputs);
        }

        // Pass 3: Assemble ordered block DTOs + Blade BlockPresentations.
        $resolvedBlocks = [];
        $presentations = [];

        foreach ($orderedEntries as $entry) {
            /** @var Placement $placement */
            $placement = $entry['placement'];
            $slotName = (string) $entry['slot'];
            $variant = $placement->variant;

            if ($entry['kind'] === 'fallback') {
                $fallbackHeading = 'Раздел временно недоступен';
                $fallbackText = 'Содержимое дополнения временно скрыто.';
                $viewObj = (object) [
                    'heading' => $fallbackHeading,
                    'text' => $fallbackText,
                    'image' => null,
                ];

                $resolvedBlocks[] = [
                    'instance' => $placement->instance,
                    'type' => $placement->type,
                    'schemaVersion' => $placement->schemaVersion,
                    'renderedBlockKey' => 'core.text-media',
                    'variant' => $entry['fallbackVariant'],
                    'preset' => $placement->preset,
                    'status' => 'unavailable',
                    'fallbackActive' => true,
                    'fallbackPackage' => $entry['fallbackPackage'],
                    'fallbackHref' => $canonicalPath,
                    'data' => [
                        'fallback' => true,
                        'package' => $entry['fallbackPackage'],
                        'heading' => $fallbackHeading,
                        'text' => $fallbackText,
                        'items' => [],
                    ],
                ];
                $presentations[] = new BlockPresentation(
                    instanceId: $placement->instance,
                    blockKey: 'core.text-media',
                    slot: $slotName,
                    variant: 'default',
                    viewData: $viewObj,
                );

                continue;
            }

            if ($entry['kind'] === 'image-block') {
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

                $resolvedBlocks[] = [
                    'instance' => $placement->instance,
                    'type' => $placement->type,
                    'schemaVersion' => $placement->schemaVersion,
                    'variant' => $variant ?? 'default',
                    'status' => 'ok',
                    'fallbackActive' => false,
                    'data' => [
                        'heading' => $heading,
                        'text' => $text,
                        'image' => $imageData,
                    ],
                ];
                $presentations[] = new BlockPresentation(
                    instanceId: $placement->instance,
                    blockKey: $placement->type,
                    slot: $slotName,
                    variant: $variant,
                    viewData: $viewObj,
                );

                continue;
            }

            if ($entry['kind'] === 'pickup') {
                $placed = $collected['placements'][$placement->instance] ?? [
                    'status' => 'unavailable',
                    'refs' => [],
                    'items' => [],
                    'unavailableReason' => 'source_unavailable',
                ];
                $effectiveLimit = (int) $entry['limit'];
                $collection = (string) $entry['collection'];
                $items = $placed['items'];
                $refs = $placed['refs'];
                $status = $placed['status'];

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

                $resolvedBlocks[] = [
                    'instance' => $placement->instance,
                    'type' => $placement->type,
                    'schemaVersion' => $placement->schemaVersion,
                    'variant' => $variant ?? 'default',
                    'preset' => $placement->preset,
                    'status' => $status,
                    'fallbackActive' => $status !== 'ok',
                    'fallbackHref' => $canonicalPath,
                    'data' => [
                        'collection' => $collection,
                        'limit' => $effectiveLimit,
                        'limitSource' => $entry['limitSource'],
                        'refs' => $refs,
                        'items' => $items,
                    ],
                ];
                $presentations[] = new BlockPresentation(
                    instanceId: $placement->instance,
                    blockKey: $placement->type,
                    slot: $slotName,
                    variant: $variant,
                    viewData: $viewObj,
                );

                continue;
            }

            if ($placement->type === 'store.offer-grid' && app()->bound($placement->type)) {
                // The host resolves live offers once per request, outside the generation cache.
                $offers ??= app($placement->type)->forPage($scope, $viewer);
                $limit = $placement->overrides['limit'] ?? 8;
                $items = array_slice($offers, 0, $limit);
                $refs = [];
                foreach ($items as $offer) {
                    $ref = 'offer:'.$offer->variantId;
                    $collected['entities'][$ref] = get_object_vars($offer);
                    $refs[] = $ref;
                }
                $resolvedBlocks[] = [
                    'instance' => $placement->instance, 'type' => $placement->type,
                    'schemaVersion' => $placement->schemaVersion, 'variant' => $variant ?? 'default',
                    'status' => 'ok', 'fallbackHref' => $canonicalPath, 'data' => compact('limit', 'refs'),
                ];
                $presentations[] = new BlockPresentation($placement->instance, $placement->type, $variant,
                    $slotName, (object) ['items' => $items]);
                continue;
            }

            // Generic / unknown block, with contact values resolved from the pinned generation.
            if ($entry['required']) {
                throw new PublicationException('retry_later', 503, "Required unknown block '{$placement->instance}' unavailable.");
            }
            $data = $entry['resolvedData'] ?? ($entry['formData'] ?? $placement->overrides);
            $resolvedBlocks[] = [
                'instance' => $placement->instance,
                'type' => $placement->type,
                'schemaVersion' => $placement->schemaVersion,
                'variant' => $variant ?? 'default',
                'status' => 'ok',
                'fallbackActive' => false,
                'fallbackHref' => $canonicalPath,
                'data' => $data,
            ];
            $presentations[] = new BlockPresentation(
                instanceId: $placement->instance,
                blockKey: $placement->type,
                slot: $slotName,
                variant: $variant,
                viewData: (object) $data,
            );
        }

        $menuLinks = $this->buildPinnedMenus($scope, $manifest, $locale);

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

        return new PageView(
            status: 200,
            code: 'ok',
            headers: $baseHeaders,
            generation: $pinnedGen,
            generationLabel: 'g'.$pinnedGen,
            manifestHash: $manifest->manifestHash,
            nodeId: $nodeId,
            locale: $locale,
            revision: $pageRevNum,
            revisionLabel: $pageRev->key->label($pageRev->kind),
            canonical: $canonicalUrl,
            canonicalPath: $canonicalPath,
            seo: $pageRev->body->seo,
            menu: $menuLinks,
            release: $manifest->release,
            theme: $manifest->theme,
            blocks: $resolvedBlocks,
            entities: $collected['entities'],
            presentations: $presentations,
            pinnedRegistry: $pinnedRegistry,
            cacheKey: $cacheKey,
            cacheHit: $cacheHit,
            closedFields: $pickupClosedFields,
            pinnedManifestAssets: $manifest->assets,
        );
    }

    /**
     * Unfolds decorative wrapper nodes in document order while keeping regular placements intact.
     *
     * @param list<Placement> $placements
     * @return list<Placement>
     */
    private function flattenPlacements(array $placements, BlockRegistry $registry): array
    {
        $out = [];
        foreach ($placements as $placement) {
            $spec = $registry->blocks[$placement->type] ?? null;
            $isDecorative = $spec !== null && (($spec->publicData['decorative'] ?? false) === true);
            if ($isDecorative && $placement->slots !== []) {
                foreach ($placement->slots as $childSlot) {
                    foreach ($this->flattenPlacements($childSlot->placements, $registry) as $child) {
                        $out[] = $child;
                    }
                }

                continue;
            }
            $out[] = $placement;
        }

        return $out;
    }

    /**
     * Resolves all fields declared by a registered block through the canonical layer ladder.
     * Missing fields remain absent so required-field failures are not hidden by a fallback value.
     *
     * @return array<string, mixed>|null
     */
    private function resolveRegisteredBlockData(
        Placement $placement,
        BlockRegistry $registry,
        array $shared,
        array $locked,
        array $theme,
    ): ?array {
        $spec = $registry->blocks[$placement->type] ?? null;
        if ($spec === null) {
            return null;
        }

        $schemaDefaults = [];
        foreach ($spec->fields as $field => $definition) {
            if (is_array($definition) && array_key_exists('default', $definition)) {
                $schemaDefaults[(string) $field] = $definition['default'];
            }
        }

        $resolved = [];
        foreach (array_keys($spec->fields) as $field) {
            $result = EffectiveValuesResolver::resolveFieldValue(
                resolveField: $this->resolveField,
                blockType: $placement->type,
                field: (string) $field,
                localOverrides: $placement->overrides,
                sharedValues: $shared,
                lockedValues: $locked,
                themeDefaults: $theme,
                schemaDefaults: $schemaDefaults,
            );
            if ($result['present']) {
                $resolved[(string) $field] = $result['value'];
            }
        }

        return $resolved;
    }

    /**
     * @return array{active: bool, package: ?string, variant: string}
     */
    private function evaluateExtensionFallback(SiteScope $scope, Manifest $manifest, Placement $placement): array
    {
        foreach ($manifest->activeExtensions as $ext) {
            if (($ext['blockType'] ?? null) === $placement->type && is_string($ext['package'] ?? null)) {
                $pkg = $ext['package'];
                if (isset($manifest->fallbackPackages[$pkg])) {
                    return [
                        'active' => true,
                        'package' => $pkg,
                        'variant' => (string) $manifest->fallbackPackages[$pkg],
                    ];
                }
                if ($this->extensionGate !== null) {
                    $decision = $this->extensionGate->forRender($scope, $pkg, (int) ($ext['grantVersion'] ?? 1));
                    if (!$decision['allowed'] || $decision['fallback']) {
                        return [
                            'active' => true,
                            'package' => $pkg,
                            'variant' => 'host_fallback',
                        ];
                    }
                }
            }
        }

        return ['active' => false, 'package' => null, 'variant' => ''];
    }

    /**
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

        $row = $this->generations->db()->table('mga_grants as g')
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
                if ($item->href !== null && !\FlexCMS\Content\Documents\InternalLink::isSafeHref($item->href)) {
                    continue;
                }
                $href = $item->targetNodeId !== null
                    ? ($canonicalPathByNode[$item->targetNodeId] ?? null)
                    : $item->href;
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
        $row = $this->generations->db()->table('sit_sites')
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
        $dbHosts = $this->generations->db()->table('sit_domains')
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
