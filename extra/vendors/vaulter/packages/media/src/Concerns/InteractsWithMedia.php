<?php

declare(strict_types=1);

namespace Vaulter\Media\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use Vaulter\Media\Attachments\MediaAttachmentBuilder;
use Vaulter\Media\Attachments\MediaBlobBuilder;
use Vaulter\Media\Attachments\MediaCollectionRegistry;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Conversions\MediaConversionRegistry;
use Vaulter\Media\Data\Snapshots\MediaAttachmentSnapshot;
use Vaulter\Media\Data\Snapshots\MediaConversionSnapshot;
use Vaulter\Media\Data\Snapshots\ResponsiveImageSet;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;
use Vaulter\Tenancy\Tenancy;

/**
 * Ergonomic, strictly typed Eloquent DX for attaching, ordering, reading, and converting media
 * over Vaulter's CAS + BlobPins store. Automatically releases attachment & conversion pins when
 * the owning model is permanently deleted (`vaulter-media.attachments.delete_with_owner`).
 *
 * @mixin Model
 */
#[Api(since: '1.0')]
trait InteractsWithMedia
{
    public static function bootInteractsWithMedia(): void
    {
        $event = method_exists(static::class, 'forceDeleted') ? 'forceDeleted' : 'deleted';

        static::registerModelEvent($event, static function (Model $owner): void {
            if (!Media::options()->attachments->deleteWithOwner) {
                return;
            }

            Tenancy::without(static function () use ($owner): void {
                Media::clear($owner);
            });
        });
    }

    public function registerMediaCollections(MediaCollectionRegistry $collections): void {}

    public function registerMediaConversions(MediaConversionRegistry $conversions): void {}

    public function attachMedia(MediaInput $input): MediaAttachmentBuilder
    {
        return new MediaAttachmentBuilder(Media::library(), $this, $input);
    }

    public function attachExistingBlob(int|string $blobId): MediaBlobBuilder
    {
        return new MediaBlobBuilder(Media::library(), $this, $blobId);
    }

    /** @return list<MediaAttachmentSnapshot> */
    public function media(?string $collection = null): array
    {
        return Media::list($this, $collection);
    }

    public function firstMedia(string $collection = 'default'): ?MediaAttachmentSnapshot
    {
        return Media::first($this, $collection);
    }

    public function hasMedia(string $collection = 'default'): bool
    {
        return Media::has($this, $collection);
    }

    public function firstMediaUrl(string $collection = 'default', ?string $conversion = null): ?string
    {
        return Media::firstUrl($this, $collection, $conversion);
    }

    public function firstMediaTemporaryUrl(
        string $collection,
        DateTimeInterface $expiresAt,
        ?string $conversion = null,
    ): ?string {
        return Media::firstTemporaryUrl($this, $collection, $expiresAt, $conversion);
    }

    public function firstMediaResponsiveImages(string $collection, string $conversion): ResponsiveImageSet
    {
        return Media::firstResponsiveImages($this, $collection, $conversion);
    }

    public function firstMediaSrcset(string $collection, string $conversion): ?string
    {
        return Media::firstResponsiveImages($this, $collection, $conversion)->srcset();
    }

    /** @param list<int|string> $attachmentIds */
    public function reorderMedia(string $collection, array $attachmentIds): void
    {
        Media::reorder($this, $collection, $attachmentIds);
    }

    /**
     * @param  list<SyncAttachmentItem>      $items
     * @return list<MediaAttachmentSnapshot>
     */
    public function syncMediaCollection(string $collection, array $items): array
    {
        return Media::syncCollection($this, $collection, $items);
    }

    public function setMediaFocalPoint(int|string $attachmentId, ?FocalPoint $focalPoint): MediaAttachmentSnapshot
    {
        return Media::setFocalPoint($attachmentId, $focalPoint);
    }

    public function detachMedia(int|string $attachmentId): void
    {
        Media::detach($attachmentId);
    }

    public function clearMediaCollection(?string $collection = null): int
    {
        return Media::clear($this, $collection);
    }

    /**
     * @param  list<string>|null                      $conversions
     * @return array<string, MediaConversionSnapshot>
     */
    public function generateMediaConversions(int|string $attachmentId, ?array $conversions = null): array
    {
        return Media::generateConversions($attachmentId, $conversions, $this);
    }
}
