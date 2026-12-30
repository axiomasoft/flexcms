<?php

declare(strict_types=1);

namespace FlexCMS\Media\Filament;

use FlexCMS\Dam\Contracts\AssetManager;
use FlexCMS\Dam\Data\AssetRecord;
use FlexCMS\Dam\Data\AssetUpload;
use FlexCMS\Dam\Enums\AssetVisibility;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Media\Delivery\MediaUrlBuilder;
use FlexCMS\Media\Usage\PlacementRepository;

/**
 * Service contract and DTO adapter for the MediaPicker used by Content editor (P05).
 * Full 3-pane UI polish and JsComponent arrive in P09.
 */
final readonly class MediaPicker
{
    public function __construct(
        private AssetManager $assets,
        private PlacementRepository $placements,
        private MediaUrlBuilder $urls,
    ) {}

    public function page(ExecutionContext $site, ?string $after = null, ?string $search = null, int $limit = 30): MediaPickerPage
    {
        $page = $this->assets->list($site, search: $search, after: $after, limit: $limit);

        $items = [];
        foreach ($page->items as $asset) {
            $thumb = $asset->visibility === AssetVisibility::Public && ! $asset->isRevoked()
                ? $this->urls->publicUrl(
                    $site->scope->scopeId,
                    $asset->shortId,
                    $asset->version,
                    $this->urls->specHash(400, 400, 'cover', 80, 'webp', $asset->focalX, $asset->focalY),
                    $asset->slug,
                    400,
                    'webp',
                )
                : null;
            $items[] = new MediaPickerItem(
                fileId: $asset->id,
                version: $asset->version,
                shortId: $asset->shortId,
                slug: $asset->slug,
                thumbnail: $thumb,
                visibility: $asset->visibility->value,
                focalX: $asset->focalX,
                focalY: $asset->focalY,
            );
        }

        return new MediaPickerPage($items, $page->nextCursor);
    }

    public function find(ExecutionContext $site, string $fileId): ?AssetRecord
    {
        return $this->assets->find($site, $fileId);
    }

    public function upload(
        ExecutionContext $site,
        string $requestKey,
        string $originalName,
        string $bytes,
        bool $hasSvgPermission = false,
    ): AssetRecord {
        return $this->assets->upload(
            $site,
            new AssetUpload(
                requestKey: $requestKey,
                originalName: $originalName,
                bytes: $bytes,
                hasSvgPermission: $hasSvgPermission,
            ),
        );
    }

    /**
     * @return list<array{placement: array{id: string, version: int}, locations: list<array{nodeId: string, locale: string, instance: string, slot: string}>, revoked: bool}>
     */
    public function uses(ExecutionContext $site, string $fileId): array
    {
        $rows = $this->placements->listForFile($site, $fileId);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'placement' => [
                    'id' => is_string($row->id ?? null) ? $row->id : '',
                    'version' => isset($row->file_version) && is_numeric($row->file_version) ? (int) $row->file_version : 1,
                ],
                'locations' => [[
                    'nodeId' => is_string($row->owner_id ?? null) ? $row->owner_id : '',
                    'locale' => $site->locale,
                    'instance' => is_string($row->owner_kind ?? null) ? $row->owner_kind : '',
                    'slot' => is_string($row->slot_key ?? null) ? $row->slot_key : '',
                ]],
                'revoked' => ($row->revoked_at ?? null) !== null,
            ];
        }

        return $out;
    }

    public function contextFor(ExecutionContext $site): ExecutionContext
    {
        return $site;
    }
}
