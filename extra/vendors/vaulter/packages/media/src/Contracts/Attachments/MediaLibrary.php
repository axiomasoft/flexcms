<?php

declare(strict_types=1);

namespace Vaulter\Media\Contracts\Attachments;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use Vaulter\Data\Page;
use Vaulter\Media\Attachments\MediaCollectionDefinition;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAssetSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAttachmentSnapshot;
use Vaulter\Media\Data\Snapshots\MediaConversionSnapshot;
use Vaulter\Media\Data\Snapshots\ResponsiveImageSet;
use Vaulter\Media\ValueObjects\Attachments\AssetQuery;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

/**
 * High-level, strictly typed media attachment & library contract built strictly on top of
 * Vaulter's CAS {@see BlobStore} and {@see BlobPins}.
 */
#[Api(since: '1.0')]
interface MediaLibrary
{
    /**
     * Stage, inspect (MIME + optional scanner), commit to CAS, pin via BlobPins, and attach to a model slot.
     *
     * @param array<string, mixed> $customProperties
     */
    public function attach(
        Model $owner,
        MediaInput $input,
        string $collection = 'default',
        ?string $name = null,
        ?FocalPoint $focalPoint = null,
        array $customProperties = [],
        ?string $disk = null,
    ): MediaAttachmentSnapshot;

    /**
     * Zero-copy attach an already-uploaded CAS blob (in the current tenant scope) to a model slot via BlobPins.
     *
     * @param array<string, mixed> $customProperties
     */
    public function attachBlob(
        Model $owner,
        int|string $blobId,
        string $collection = 'default',
        ?string $name = null,
        ?string $fileName = null,
        ?FocalPoint $focalPoint = null,
        array $customProperties = [],
    ): MediaAttachmentSnapshot;

    /**
     * Upload a standalone CAS blob (with MIME & optional scanner validation) without binding to a model slot.
     */
    public function uploadStandalone(MediaInput $input, ?string $disk = null): BlobSnapshot;

    /** Resolve the declared definition for a collection on $owner, or null if ad-hoc. */
    public function collectionDefinition(Model $owner, string $collection): ?MediaCollectionDefinition;

    /** @return list<MediaAttachmentSnapshot> */
    public function list(Model $owner, ?string $collection = null): array;

    public function first(Model $owner, string $collection = 'default'): ?MediaAttachmentSnapshot;

    public function find(int|string $attachmentId): ?MediaAttachmentSnapshot;

    public function has(Model $owner, string $collection = 'default'): bool;

    /**
     * Reorder attachments inside $collection according to the provided ID sequence.
     *
     * @param list<int|string> $attachmentIds
     */
    public function reorder(Model $owner, string $collection, array $attachmentIds): void;

    /**
     * Atomically synchronize a model's collection to the ordered list of desired items:
     * uploads new inputs, zero-copy attaches existing blobs, updates metadata/order, and detaches removed items.
     *
     * @param  list<SyncAttachmentItem>      $items
     * @return list<MediaAttachmentSnapshot>
     */
    public function syncCollection(Model $owner, string $collection, array $items): array;

    public function setFocalPoint(int|string $attachmentId, ?FocalPoint $focalPoint): MediaAttachmentSnapshot;

    /** @param array<string, mixed> $customProperties */
    public function updateProperties(int|string $attachmentId, array $customProperties, ?string $name = null): MediaAttachmentSnapshot;

    /** Detach one attachment and atomically unpin its source + conversion blobs. */
    public function detach(int|string $attachmentId): void;

    /** Detach all attachments in a model's collection (or all collections when null) and unpin their blobs. */
    public function clear(Model $owner, ?string $collection = null): int;

    /** Resolve URL for the first attachment in $collection (or collection fallback URL when empty). */
    public function firstUrl(Model $owner, string $collection = 'default', ?string $conversion = null): ?string;

    /** Resolve temporary/signed URL for the first attachment in $collection. */
    public function firstTemporaryUrl(Model $owner, string $collection, DateTimeInterface $expiresAt, ?string $conversion = null): ?string;

    /** Resolve URL for a specific attachment (and optional conversion). */
    public function url(int|string $attachmentId, ?string $conversion = null): ?string;

    /** Resolve temporary/signed URL for a specific attachment (and optional conversion). */
    public function temporaryUrl(int|string $attachmentId, DateTimeInterface $expiresAt, ?string $conversion = null): ?string;

    /** Resolve responsive image set (`srcset`) for a specific attachment + conversion preset. */
    public function responsiveImages(int|string $attachmentId, string $conversion): ResponsiveImageSet;

    /** Resolve responsive image set (`srcset`) for the first attachment in $collection. */
    public function firstResponsiveImages(Model $owner, string $collection, string $conversion): ResponsiveImageSet;

    /**
     * Generate (or reuse via CAS spec_hash) materialized conversions for an attachment.
     *
     * @param  list<string>|null                      $conversions null generates all applicable registered conversions
     * @return array<string, MediaConversionSnapshot>
     */
    public function generateConversions(int|string $attachmentId, ?array $conversions = null, ?Model $owner = null): array;

    /**
     * Browse reusable CAS assets within the current tenant scope (deduplicated by `blobId`).
     *
     * @return Page<MediaAssetSnapshot>
     */
    public function browseAssets(?AssetQuery $query = null): Page;

    /** Resolve a displayable preview snapshot for a standalone blob ID in the current tenant scope. */
    public function assetForBlob(int|string $blobId): ?MediaAssetSnapshot;
}
