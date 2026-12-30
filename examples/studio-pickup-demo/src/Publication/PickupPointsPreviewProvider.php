<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Publication;

use Examples\PickupDemo\Queries\PreparePointSnapshot;
use FlexCMS\Content\Blueprints\Snapshots\CollectionKey;
use FlexCMS\Content\Blueprints\Snapshots\RecordSnapshot;
use FlexCMS\Content\Contracts\BlockPreviewProvider;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\QueryException;
use stdClass;

final class PickupPointsPreviewProvider implements BlockPreviewProvider
{
    public const string BLOCK_TYPE = 'studio.pickup-points';

    public function supports(string $blockType): bool
    {
        return $blockType === self::BLOCK_TYPE;
    }

    public function hydratePreview(
        ExecutionContext $scope,
        Principal $viewer,
        Placement $placement,
        stdClass $viewData,
        array $specFields,
        array $lang,
        array $effectiveFields,
        ?object $snapshot = null,
    ): array {
        $resolvedSnapshot = $snapshot instanceof RecordSnapshot
            ? $snapshot
            : $this->resolveSnapshot($scope, $viewer, $placement);

        $limit = (int) ($effectiveFields['limit'] ?? ($specFields['limit']['default'] ?? 2));
        $viewData->label = (string) ($lang['label'] ?? 'Пункты выдачи');
        $viewData->emptyText = (string) ($lang['empty'] ?? 'Пока нет доступных пунктов.');

        $renderedItemKeys = [];
        $items = [];
        $rawItems = $resolvedSnapshot instanceof RecordSnapshot ? array_slice($resolvedSnapshot->items, 0, $limit) : [];
        foreach ($rawItems as $row) {
            $item = new stdClass;
            $item->id = (string) ($row['id'] ?? '');
            if ($item->id !== '') {
                $renderedItemKeys[] = $item->id;
            }
            $item->title = (string) ($row['title'] ?? '');
            $item->address = (string) ($row['address'] ?? '');
            if (isset($row['district']) && is_string($row['district'])) {
                $item->district = $row['district'];
            }
            if (isset($row['message']) && is_string($row['message'])) {
                $item->message = $row['message'];
            }
            $items[] = $item;
        }
        $viewData->items = $items;

        return $renderedItemKeys;
    }

    public function sourceLink(string $blockType): ?string
    {
        return $blockType === self::BLOCK_TYPE ? self::BLOCK_TYPE : null;
    }

    public function strictAllowedLayers(string $blockType): bool
    {
        return false;
    }

    public function describeSnapshot(object $snapshot): ?array
    {
        if (! $snapshot instanceof RecordSnapshot) {
            return null;
        }

        return [
            'revision' => $snapshot->revision,
            'sourceDigest' => $snapshot->sourceDigest,
            'itemKeys' => array_map(static fn (array $r): string => is_scalar($r['id'] ?? null) ? (string) $r['id'] : '', $snapshot->items),
            'count' => count($snapshot->items),
        ];
    }

    public function attachItemMarkers(stdClass $viewData, array $itemTokens): void
    {
        if (! isset($viewData->items) || ! is_array($viewData->items)) {
            return;
        }
        foreach ($viewData->items as $rowObj) {
            if (! is_object($rowObj)) {
                continue;
            }
            $rawId = property_exists($rowObj, 'id') ? $rowObj->id : null;
            $itemId = is_scalar($rawId) ? (string) $rawId : '';
            if ($itemId !== '' && isset($itemTokens[$itemId])) {
                /** @var stdClass $rowObj */
                $rowObj->previewRef = $itemTokens[$itemId];
            }
        }
    }

    private function resolveSnapshot(ExecutionContext $scope, Principal $viewer, Placement $placement): ?RecordSnapshot
    {
        if (function_exists('app') && app()->bound(RecordSnapshot::class)) {
            $bound = app(RecordSnapshot::class);
            if ($bound->installationId === $scope->installationId && $bound->scope->scopeId === $scope->scope->scopeId) {
                return $bound;
            }
        }
        if (function_exists('app') && app()->bound(PreparePointSnapshot::class)) {
            $cityId = isset($placement->overrides['cityId']) && is_string($placement->overrides['cityId'])
                ? $placement->overrides['cityId']
                : 'c1';
            try {
                return app(PreparePointSnapshot::class)->handle(
                    $scope,
                    $viewer,
                    new CollectionKey(cityId: $cityId, limit: 12, schemaVersion: 2),
                );
            } catch (\RuntimeException|ContentException|QueryException) {
                return null;
            }
        }

        return null;
    }
}
