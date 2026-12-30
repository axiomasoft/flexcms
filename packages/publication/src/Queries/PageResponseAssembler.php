<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\GlobalBody;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\ContentBridge;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Formatting\SafeRichTextRenderer;

/**
 * Assembles ordered block DTOs, Blade BlockPresentations, entity maps, and
 * pinned navigation links for ResolvePage.
 */
final readonly class PageResponseAssembler
{
    public function __construct(
        private DocumentRepository $documentRows,
        private MediaGrantVisibilityFilter $mediaFilter,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $orderedEntries
     * @param  array{placements: array<string, array<string, mixed>>, entities: array<string, array<string, mixed>>}  $collected
     * @param  array<string, array<string, mixed>>  $grantsByPlacement
     * @return array{
     *     blocks: list<array<string, mixed>>,
     *     presentations: list<BlockPresentation>,
     *     entities: array<string, array<string, mixed>>
     * }
     */
    public function assembleBlocks(
        object $scope,
        object $viewer,
        Manifest $manifest,
        string $locale,
        string $nodeId,
        string $canonicalPath,
        array $orderedEntries,
        array $collected,
        array $grantsByPlacement,
        ?BlockSnapshotRegistry $snapshotRegistry,
    ): array {
        $resolvedBlocks = [];
        $presentations = [];
        $entities = $collected['entities'];
        $liveRequestCache = [];

        foreach ($orderedEntries as $entry) {
            /** @var Placement $placement */
            $placement = $entry['placement'];
            $slotName = (string) $entry['slot'];
            $variant = $placement->variant;

            if ($entry['kind'] === 'fallback') {
                $fallbackHeading = self::trans('public.fallback_heading', 'Раздел временно недоступен');
                $fallbackText = self::trans('public.fallback_text', 'Содержимое дополнения временно скрыто.');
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
                    variant: 'default',
                    slot: $slotName,
                    viewData: $viewObj,
                );

                continue;
            }

            if ($entry['kind'] === 'image-block') {
                $heading = (string) ($placement->overrides['heading'] ?? '');
                $text = (string) ($placement->overrides['text'] ?? '');
                $imageData = $this->mediaFilter->resolveVisibleImage(
                    scope: $scope,
                    manifest: $manifest,
                    locale: $locale,
                    nodeId: $nodeId,
                    instance: $placement->instance,
                    rawImg: $placement->overrides['image'] ?? null,
                    grantsByPlacement: $grantsByPlacement,
                );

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
                    'revocable' => $imageData !== null,
                    'data' => [
                        'heading' => $heading,
                        'text' => $text,
                        'image' => $imageData,
                    ],
                ];
                $presentations[] = new BlockPresentation(
                    instanceId: $placement->instance,
                    blockKey: $placement->type,
                    variant: $variant,
                    slot: $slotName,
                    viewData: $viewObj,
                );

                continue;
            }

            if ($entry['kind'] === 'collection') {
                $placed = $collected['placements'][$placement->instance] ?? [
                    'status' => 'unavailable',
                    'refs' => [],
                    'items' => [],
                    'unavailableReason' => 'source_unavailable',
                ];
                $effectiveLimit = (int) $entry['limit'];
                $collection = (string) ($entry['collection'] ?? 'default');
                $items = $placed['items'];
                $refs = $placed['refs'];
                $status = $placed['status'];

                $viewItems = array_map(
                    static function (array $row): object {
                        $projected = $row;
                        $projected['id'] = is_string($row['id'] ?? null) ? $row['id'] : '';
                        $projected['title'] = is_string($row['title'] ?? null) ? $row['title'] : '';
                        $projected['status'] = is_string($row['status'] ?? null) ? $row['status'] : 'informational';

                        return (object) $projected;
                    },
                    $items,
                );

                $defaultLabel = self::trans('public.collection_default_label', 'Items');
                $defaultEmpty = self::trans('public.collection_default_empty', 'No items found');
                $viewObj = (object) [
                    'label' => is_string($entry['label'] ?? null) && $entry['label'] !== '' ? $entry['label'] : $defaultLabel,
                    'emptyText' => is_string($entry['emptyText'] ?? null) && $entry['emptyText'] !== '' ? $entry['emptyText'] : $defaultEmpty,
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
                    variant: $variant,
                    slot: $slotName,
                    viewData: $viewObj,
                );

                continue;
            }

            $liveProvider = $snapshotRegistry?->forBlock($placement->type);
            if ($liveProvider instanceof BlockSnapshotProvider && $liveProvider->isLive($placement->type)) {
                $liveResult = $liveProvider->resolveLive($scope, $viewer, $placement, [
                    'slot' => $slotName,
                    'variant' => $variant,
                    'canonicalPath' => $canonicalPath,
                    'requestCache' => $liveRequestCache,
                ]);
                if ($liveResult !== null) {
                    $liveRequestCache = $liveResult['requestCache'];
                    foreach ($liveResult['entities'] as $ref => $facts) {
                        $entities[$ref] = $facts;
                    }
                    $resolvedBlocks[] = $liveResult['block'];
                    $presentations[] = new BlockPresentation(
                        instanceId: $placement->instance,
                        blockKey: $placement->type,
                        variant: $variant,
                        slot: $slotName,
                        viewData: $liveResult['viewData'],
                    );

                    continue;
                }
            }

            if ($entry['required'] === true) {
                throw new PublicationException('retry_later', 503, "Required unknown block '{$placement->instance}' unavailable.");
            }
            $data = $entry['resolvedData'] ?? ($entry['formData'] ?? $placement->overrides);
            if ($placement->type === 'core.rich-text' && is_array($data) && is_string($data['markdown'] ?? null)) {
                $data['nodes'] = SafeRichTextRenderer::parse($data['markdown']);
            }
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
                variant: $variant,
                slot: $slotName,
                viewData: (object) $data,
            );
        }

        return [
            'blocks' => $resolvedBlocks,
            'presentations' => $presentations,
            'entities' => $entities,
        ];
    }

    /**
     * @return list<array{menuId: string, label: string, href: string, targetNodeId: ?string, openInNewTab?: bool, children?: list<array{label: string, href: string, targetNodeId: ?string, openInNewTab?: bool}>}>
     */
    public function buildPinnedMenus(object $scope, Manifest $manifest, string $locale): array
    {
        $canonicalPathByNode = [];
        foreach ($manifest->routes as $route) {
            if ($route->kind === 'canonical' && $route->owner === 'cms.content' && $route->locale === $locale) {
                $canonicalPathByNode[$route->target] = CompileRoutes::encodeCanonicalPath($route->normalizedPath);
            }
        }

        $nonMenuIds = array_fill_keys(ContentBridge::sectionIds($this->documentRows, $scope), true);
        foreach (ContentBridge::pageKeys($this->documentRows, $scope) as $pageKey) {
            $nonMenuIds[$pageKey->nodeId] = true;
        }

        $links = [];
        $nodeIds = array_keys($manifest->documents);
        sort($nodeIds, SORT_STRING);
        foreach ($nodeIds as $nodeId) {
            if (! isset($manifest->documents[$nodeId][$locale]) || isset($nonMenuIds[$nodeId])) {
                continue;
            }
            $rev = ContentBridge::readRevision(
                $this->documentRows,
                $scope,
                new RevisionKey(ContentBridge::documentKey($scope, $nodeId, $locale), $manifest->documents[$nodeId][$locale]),
            );
            if (! $rev->body instanceof MenuBody) {
                continue;
            }
            foreach ($rev->body->items as $item) {
                if ($item->href !== null && ! InternalLink::isSafeHref($item->href)) {
                    continue;
                }
                $href = $item->targetNodeId !== null
                    ? ($canonicalPathByNode[$item->targetNodeId] ?? null)
                    : $item->href;
                if ($href === null || $href === '') {
                    continue;
                }
                $entry = [
                    'menuId' => $nodeId,
                    'label' => $item->label,
                    'href' => $href,
                    'targetNodeId' => $item->targetNodeId,
                ];
                if ($item->openInNewTab) {
                    $entry['openInNewTab'] = true;
                }
                if ($item->children !== []) {
                    $children = [];
                    foreach ($item->children as $child) {
                        if ($child->href !== null && ! InternalLink::isSafeHref($child->href)) {
                            continue;
                        }
                        $childHref = $child->targetNodeId !== null
                            ? ($canonicalPathByNode[$child->targetNodeId] ?? null)
                            : $child->href;
                        if ($childHref === null || $childHref === '') {
                            continue;
                        }
                        $childEntry = [
                            'label' => $child->label,
                            'href' => $childHref,
                            'targetNodeId' => $child->targetNodeId,
                        ];
                        if ($child->openInNewTab) {
                            $childEntry['openInNewTab'] = true;
                        }
                        $children[] = $childEntry;
                    }
                    if ($children !== []) {
                        $entry['children'] = $children;
                    }
                }
                $links[] = $entry;
            }
        }

        return $links;
    }

    /**
     * Loads pinned `NodeKind::Global` documents from the active release manifest
     * so site-wide settings (header, footer, contacts, banners) are available to layouts.
     *
     * @return array<string, array<string, mixed>>
     */
    public function buildPinnedGlobals(object $scope, Manifest $manifest, string $locale): array
    {
        $nonGlobalIds = array_fill_keys(ContentBridge::sectionIds($this->documentRows, $scope), true);
        foreach (ContentBridge::pageKeys($this->documentRows, $scope) as $pageKey) {
            $nonGlobalIds[$pageKey->nodeId] = true;
        }

        $globals = [];
        $nodeIds = array_keys($manifest->documents);
        sort($nodeIds, SORT_STRING);

        foreach ($nodeIds as $nodeId) {
            if (! isset($manifest->documents[$nodeId][$locale]) || isset($nonGlobalIds[$nodeId])) {
                continue;
            }
            $rev = ContentBridge::readRevision(
                $this->documentRows,
                $scope,
                new RevisionKey(ContentBridge::documentKey($scope, $nodeId, $locale), $manifest->documents[$nodeId][$locale]),
            );
            if ($rev->body instanceof GlobalBody) {
                $key = $rev->body->handle !== '' ? $rev->body->handle : $nodeId;
                $globals[$key] = $rev->body->values;
            } elseif ($rev->kind === NodeKind::Global && $rev->body instanceof SectionBody) {
                $globals[$nodeId] = $rev->body->values;
            }
        }

        ksort($globals, SORT_STRING);

        return $globals;
    }

    private static function trans(string $key, string $fallback): string
    {
        if (! function_exists('__')) {
            return $fallback;
        }
        $translated = __($key);

        return is_string($translated) && $translated !== $key ? $translated : $fallback;
    }
}
