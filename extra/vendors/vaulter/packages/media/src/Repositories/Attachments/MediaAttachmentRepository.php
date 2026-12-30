<?php

declare(strict_types=1);

namespace Vaulter\Media\Repositories\Attachments;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;
use Vaulter\Media\Models\Attachments\MediaAttachment;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Persistence queries and mutations for `v_media_attachments`. Every write runs inside the caller's
 * `VaulterDatabase::transaction()` alongside `BlobPins` pinning/unpinning.
 */
#[Internal]
final readonly class MediaAttachmentRepository
{
    /**
     * @param array<string, mixed> $customProperties
     */
    public function create(
        int|string|null $tenantId,
        string $modelType,
        int|string $modelId,
        string $collection,
        int|string $blobId,
        string $name,
        string $fileName,
        string $mimeType,
        int $sizeBytes,
        ?int $width,
        ?int $height,
        ?FocalPoint $focalPoint,
        int $sortOrder,
        array $customProperties,
    ): MediaAttachment {
        $attachment = new MediaAttachment;
        $attachment->forceFill([
            'tenant_id' => $tenantId,
            'model_type' => $modelType,
            'model_id' => $modelId,
            'collection' => $collection,
            'blob_id' => $blobId,
            'name' => $name,
            'file_name' => $fileName,
            'mime_type' => $mimeType,
            'size_bytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
            'focal_x' => $focalPoint !== null ? number_format($focalPoint->x, 4, '.', '') : null,
            'focal_y' => $focalPoint !== null ? number_format($focalPoint->y, 4, '.', '') : null,
            'sort_order' => $sortOrder,
            'custom_properties' => $customProperties === [] ? null : $customProperties,
        ]);
        $attachment->save();

        return $attachment;
    }

    public function findById(int|string $id, int|string|null $tenantId = null, bool $enforceTenant = false): ?MediaAttachment
    {
        $query = MediaAttachment::query()->with(['blob', 'conversions.blob'])->whereKey($id);

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        return $query->first();
    }

    public function findForUpdate(int|string $id, int|string|null $tenantId = null, bool $enforceTenant = false): ?MediaAttachment
    {
        $query = MediaAttachment::query()->whereKey($id)->lockForUpdate();

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        return $query->first();
    }

    /** @return list<MediaAttachment> */
    public function listForOwner(
        string $modelType,
        int|string $modelId,
        ?string $collection = null,
        int|string|null $tenantId = null,
        bool $enforceTenant = false,
    ): array {
        $query = MediaAttachment::query()
            ->with(['blob', 'conversions.blob'])
            ->where('model_type', $modelType)
            ->where('model_id', $modelId);

        if ($collection !== null) {
            $query->where('collection', $collection);
        }

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        /** @var list<MediaAttachment> $rows */
        $rows = $query->orderBy('sort_order')->orderBy('id')->get()->all();

        return $rows;
    }

    public function countForSlot(string $modelType, int|string $modelId, string $collection): int
    {
        return MediaAttachment::query()
            ->where('model_type', $modelType)
            ->where('model_id', $modelId)
            ->where('collection', $collection)
            ->count();
    }

    public function nextSortOrder(string $modelType, int|string $modelId, string $collection): int
    {
        $max = MediaAttachment::query()
            ->where('model_type', $modelType)
            ->where('model_id', $modelId)
            ->where('collection', $collection)
            ->max('sort_order');

        return is_numeric($max) ? ((int) $max) + 1 : 0;
    }

    public function updateSortOrder(MediaAttachment $attachment, int $sortOrder): void
    {
        $attachment->forceFill(['sort_order' => $sortOrder])->save();
    }

    public function updateFocalPoint(MediaAttachment $attachment, ?FocalPoint $focalPoint): void
    {
        $attachment->forceFill([
            'focal_x' => $focalPoint !== null ? number_format($focalPoint->x, 4, '.', '') : null,
            'focal_y' => $focalPoint !== null ? number_format($focalPoint->y, 4, '.', '') : null,
        ])->save();
    }

    /** @param array<string, mixed> $customProperties */
    public function updateMetadata(MediaAttachment $attachment, ?string $name, array $customProperties): void
    {
        $attributes = ['custom_properties' => $customProperties === [] ? null : $customProperties];
        if ($name !== null) {
            $attributes['name'] = $name;
        }
        $attachment->forceFill($attributes)->save();
    }

    public function delete(MediaAttachment $attachment): void
    {
        $attachment->delete();
    }

    public function latestForBlob(int|string $blobId, int|string|null $tenantId, bool $enforceTenant): ?MediaAttachment
    {
        $query = MediaAttachment::query()->with('blob')->where('blob_id', $blobId);

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Load tenant-scoped attachments matching browse filters, newest first, for blob deduplication.
     *
     * @param  list<string>                     $mimeTypes
     * @return Collection<int, MediaAttachment>
     */
    public function queryLibraryAttachments(
        int|string|null $tenantId,
        bool $enforceTenant,
        ?string $search,
        array $mimeTypes,
        ?string $collection,
    ): Collection {
        $query = MediaAttachment::query()->with(['blob', 'conversions.blob']);

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        if ($collection !== null && $collection !== '') {
            $query->where('collection', $collection);
        }

        if ($search !== null && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($search)));
            $needle = '%'.$escaped.'%';
            $query->where(static function (Builder $nested) use ($needle): void {
                $nested->whereRaw('LOWER(name) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(file_name) LIKE ?', [$needle]);
            });
        }

        if ($mimeTypes !== []) {
            $query->where(static function (Builder $nested) use ($mimeTypes): void {
                foreach ($mimeTypes as $pattern) {
                    $normalized = strtolower(trim($pattern));
                    if ($normalized === '' || $normalized === '*/*') {
                        continue;
                    }
                    if (str_ends_with($normalized, '/*')) {
                        $prefix = substr($normalized, 0, -1);
                        $nested->orWhere('mime_type', 'like', $prefix.'%');
                    } else {
                        $nested->orWhere('mime_type', $normalized);
                    }
                }
            });
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /** @param Builder<MediaAttachment> $query */
    private function applyTenantFilter(Builder $query, int|string|null $tenantId): void
    {
        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }
    }
}
