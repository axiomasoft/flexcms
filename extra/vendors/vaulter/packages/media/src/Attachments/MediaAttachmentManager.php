<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use RuntimeException;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Data\Page;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Contracts\Attachments\HasMedia;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Conversions\GenerateAttachmentConversionsJob;
use Vaulter\Media\Conversions\MediaConversionGenerator;
use Vaulter\Media\Conversions\MediaConversionRegistry;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAssetSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAttachmentSnapshot;
use Vaulter\Media\Data\Snapshots\MediaUrlContext;
use Vaulter\Media\Data\Snapshots\ResponsiveImageSet;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Enums\Cas\ScanVerdict;
use Vaulter\Media\Exceptions\Attachments\AttachmentNotFoundException;
use Vaulter\Media\Exceptions\Attachments\InfectedMediaException;
use Vaulter\Media\Exceptions\Attachments\MediaCollectionConstraintException;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\Models\Attachments\MediaAttachment;
use Vaulter\Media\Models\Attachments\MediaConversion;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Repositories\Attachments\MediaAttachmentRepository;
use Vaulter\Media\ValueObjects\Attachments\AssetQuery;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Support\Identity;
use Vaulter\Tenancy\TenancyBypass;

/**
 * Default {@see MediaLibrary} implementation built strictly over {@see BlobStore} and {@see BlobPins}.
 */
#[Internal]
final readonly class MediaAttachmentManager implements MediaLibrary
{
    public const string PIN_OWNER_TYPE = 'media.attachment';

    /** @param (Closure(): ?ContentScanner)|null $resolveScanner */
    public function __construct(
        private BlobStore $blobStore,
        private ContentStore $contentStore,
        private BlobPins $blobPins,
        private VaulterDatabase $database,
        private MediaOptions $mediaOptions,
        private IdsOptions $idsOptions,
        private TenancyOptions $tenancyOptions,
        private Container $container,
        private TenancyBypass $tenancyBypass,
        private MediaAttachmentRepository $attachments,
        private MediaConversionGenerator $conversionGenerator,
        private MediaUrlResolver $urlResolver,
        private MimeTypeInspector $mimeInspector,
        private Dispatcher $dispatcher,
        private ?Closure $resolveScanner = null,
    ) {}

    public function attach(
        Model $owner,
        MediaInput $input,
        string $collection = 'default',
        ?string $name = null,
        ?FocalPoint $focalPoint = null,
        array $customProperties = [],
        ?string $disk = null,
    ): MediaAttachmentSnapshot {
        $this->assertOwnerPersisted($owner);
        $definition = $this->resolveCollectionOrFail($owner, $collection);
        $tenantId = $this->currentTenantId();
        $targetDisk = $disk ?? $definition?->diskName() ?? $this->mediaOptions->disk();

        $prepared = $this->stageAndCommitInput(
            input: $input,
            collection: $collection,
            definition: $definition,
            tenantId: $tenantId,
            disk: $targetDisk,
        );

        $attachment = $this->database->transaction(function () use (
            $owner,
            $collection,
            $definition,
            $tenantId,
            $prepared,
            $name,
            $focalPoint,
            $customProperties,
        ): MediaAttachment {
            $modelType = $owner->getMorphClass();
            $modelId = $this->ownerKey($owner);
            $this->lockSlot($modelType, $modelId, $collection);

            if ($definition?->isSingleFile() === true) {
                $this->clearSlotInTransaction($modelType, $modelId, $collection);
            } elseif ($definition?->maxFilesLimit() !== null) {
                $limit = $definition->maxFilesLimit();
                if ($this->attachments->countForSlot($modelType, $modelId, $collection) >= $limit) {
                    throw MediaCollectionConstraintException::collectionLimitExceeded($collection, $limit);
                }
            }

            $fileName = $prepared['fileName'];
            $displayName = $name !== null && trim($name) !== ''
                ? mb_substr(trim($name), 0, 255)
                : $this->mimeInspector->displayNameFromFileName($fileName);

            $row = $this->attachments->create(
                tenantId: $tenantId,
                modelType: $modelType,
                modelId: $modelId,
                collection: $collection,
                blobId: $prepared['blob']->id,
                name: $displayName,
                fileName: $fileName,
                mimeType: $prepared['mime'],
                sizeBytes: $prepared['blob']->sizeBytes,
                width: $prepared['width'],
                height: $prepared['height'],
                focalPoint: $focalPoint,
                sortOrder: $this->attachments->nextSortOrder($modelType, $modelId, $collection),
                customProperties: $customProperties,
            );

            $this->blobPins->pin($prepared['blob']->id, self::PIN_OWNER_TYPE, self::pinReferenceKey($row->id));

            return $row;
        });

        $this->maybeAutoGenerateConversions($attachment, $owner);

        return $this->reloadSnapshot($attachment);
    }

    public function attachBlob(
        Model $owner,
        int|string $blobId,
        string $collection = 'default',
        ?string $name = null,
        ?string $fileName = null,
        ?FocalPoint $focalPoint = null,
        array $customProperties = [],
    ): MediaAttachmentSnapshot {
        $this->assertOwnerPersisted($owner);
        $definition = $this->resolveCollectionOrFail($owner, $collection);
        $tenantId = $this->currentTenantId();
        $meta = $this->inspectExistingBlob($blobId, $tenantId, $collection, $definition, $fileName);

        $attachment = $this->database->transaction(function () use (
            $owner,
            $collection,
            $definition,
            $tenantId,
            $meta,
            $name,
            $focalPoint,
            $customProperties,
        ): MediaAttachment {
            $modelType = $owner->getMorphClass();
            $modelId = $this->ownerKey($owner);
            $this->lockSlot($modelType, $modelId, $collection);

            if ($definition?->isSingleFile() === true) {
                $this->clearSlotInTransaction($modelType, $modelId, $collection);
            } elseif ($definition?->maxFilesLimit() !== null) {
                $limit = $definition->maxFilesLimit();
                if ($this->attachments->countForSlot($modelType, $modelId, $collection) >= $limit) {
                    throw MediaCollectionConstraintException::collectionLimitExceeded($collection, $limit);
                }
            }

            $displayName = $name !== null && trim($name) !== ''
                ? mb_substr(trim($name), 0, 255)
                : $meta['name'];

            $row = $this->attachments->create(
                tenantId: $tenantId,
                modelType: $modelType,
                modelId: $modelId,
                collection: $collection,
                blobId: $meta['blob']->id,
                name: $displayName,
                fileName: $meta['fileName'],
                mimeType: $meta['mime'],
                sizeBytes: $meta['blob']->size_bytes,
                width: $meta['width'],
                height: $meta['height'],
                focalPoint: $focalPoint,
                sortOrder: $this->attachments->nextSortOrder($modelType, $modelId, $collection),
                customProperties: $customProperties,
            );

            $this->blobPins->pin($meta['blob']->id, self::PIN_OWNER_TYPE, self::pinReferenceKey($row->id));

            return $row;
        });

        $this->maybeAutoGenerateConversions($attachment, $owner);

        return $this->reloadSnapshot($attachment);
    }

    public function uploadStandalone(MediaInput $input, ?string $disk = null): BlobSnapshot
    {
        $tenantId = $this->currentTenantId();
        $prepared = $this->stageAndCommitInput(
            input: $input,
            collection: 'default',
            definition: null,
            tenantId: $tenantId,
            disk: $disk ?? $this->mediaOptions->disk(),
        );

        return $prepared['blob'];
    }

    public function collectionDefinition(Model $owner, string $collection): ?MediaCollectionDefinition
    {
        if (!$owner instanceof HasMedia) {
            return null;
        }

        $registry = new MediaCollectionRegistry;
        $owner->registerMediaCollections($registry);

        return $registry->get($collection);
    }

    public function list(Model $owner, ?string $collection = null): array
    {
        if (!$owner->exists) {
            return [];
        }

        $rows = $this->attachments->listForOwner(
            modelType: $owner->getMorphClass(),
            modelId: $this->ownerKey($owner),
            collection: $collection,
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
        );

        return array_map($this->toSnapshot(...), $rows);
    }

    public function first(Model $owner, string $collection = 'default'): ?MediaAttachmentSnapshot
    {
        $items = $this->list($owner, $collection);

        return $items[0] ?? null;
    }

    public function find(int|string $attachmentId): ?MediaAttachmentSnapshot
    {
        $row = $this->attachments->findById(
            id: $attachmentId,
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
        );

        return $row !== null ? $this->toSnapshot($row) : null;
    }

    public function has(Model $owner, string $collection = 'default'): bool
    {
        return $this->first($owner, $collection) !== null;
    }

    public function reorder(Model $owner, string $collection, array $attachmentIds): void
    {
        $this->assertOwnerPersisted($owner);
        $modelType = $owner->getMorphClass();
        $modelId = $this->ownerKey($owner);

        $this->database->transaction(function () use ($modelType, $modelId, $collection, $attachmentIds): void {
            $this->lockSlot($modelType, $modelId, $collection);

            $existing = $this->attachments->listForOwner(
                modelType: $modelType,
                modelId: $modelId,
                collection: $collection,
                tenantId: $this->currentTenantId(),
                enforceTenant: $this->shouldEnforceTenant(),
            );

            $byId = [];
            foreach ($existing as $row) {
                $byId[Identity::stringify($row->getKey())] = $row;
            }

            $ordered = [];
            foreach ($attachmentIds as $id) {
                $key = Identity::stringify($id);
                if (isset($byId[$key])) {
                    $ordered[] = $byId[$key];
                    unset($byId[$key]);
                }
            }

            foreach ($byId as $remaining) {
                $ordered[] = $remaining;
            }

            foreach ($ordered as $position => $row) {
                if ($row->sort_order !== $position) {
                    $this->attachments->updateSortOrder($row, $position);
                }
            }
        });
    }

    public function syncCollection(Model $owner, string $collection, array $items): array
    {
        $this->assertOwnerPersisted($owner);
        $definition = $this->resolveCollectionOrFail($owner, $collection);

        if ($definition?->isSingleFile() === true && count($items) > 1) {
            throw MediaCollectionConstraintException::collectionLimitExceeded($collection, 1);
        }

        if ($definition?->maxFilesLimit() !== null && count($items) > $definition->maxFilesLimit()) {
            throw MediaCollectionConstraintException::collectionLimitExceeded($collection, $definition->maxFilesLimit());
        }

        $tenantId = $this->currentTenantId();
        $targetDisk = $definition?->diskName() ?? $this->mediaOptions->disk();

        // Stage, scan, validate, and commit all new inputs / inspect existing blobs OUTSIDE the transaction.
        $preparedInputs = [];
        $preparedBlobs = [];
        foreach ($items as $index => $item) {
            if ($item->input !== null) {
                $preparedInputs[$index] = $this->stageAndCommitInput(
                    input: $item->input,
                    collection: $collection,
                    definition: $definition,
                    tenantId: $tenantId,
                    disk: $targetDisk,
                );
            } elseif ($item->blobId !== null) {
                $preparedBlobs[$index] = $this->inspectExistingBlob(
                    blobId: $item->blobId,
                    tenantId: $tenantId,
                    collection: $collection,
                    definition: $definition,
                    overrideFileName: $item->fileName,
                );
            }
        }

        $modelType = $owner->getMorphClass();
        $modelId = $this->ownerKey($owner);

        $newlyCreated = [];

        $this->database->transaction(function () use (
            $modelType,
            $modelId,
            $collection,
            $tenantId,
            $items,
            $preparedInputs,
            $preparedBlobs,
            &$newlyCreated,
        ): void {
            $this->lockSlot($modelType, $modelId, $collection);

            $existing = $this->attachments->listForOwner(
                modelType: $modelType,
                modelId: $modelId,
                collection: $collection,
                tenantId: $tenantId,
                enforceTenant: $this->shouldEnforceTenant(),
            );

            $existingById = [];
            foreach ($existing as $row) {
                $existingById[Identity::stringify($row->getKey())] = $row;
            }

            $keptIds = [];
            foreach ($items as $item) {
                if ($item->attachmentId !== null) {
                    $keptIds[Identity::stringify($item->attachmentId)] = true;
                }
            }

            // Detach removed items first (unpinning both attachment and conversion pins).
            foreach ($existingById as $id => $row) {
                if (!isset($keptIds[$id])) {
                    $this->detachModelInTransaction($row);
                    unset($existingById[$id]);
                }
            }

            foreach ($items as $position => $item) {
                if ($item->attachmentId !== null) {
                    $key = Identity::stringify($item->attachmentId);
                    $row = $existingById[$key] ?? throw AttachmentNotFoundException::forId($item->attachmentId);

                    if ($row->sort_order !== $position) {
                        $this->attachments->updateSortOrder($row, $position);
                    }

                    if ($item->customProperties !== null || $item->name !== null) {
                        $this->attachments->updateMetadata(
                            attachment: $row,
                            name: $item->name,
                            customProperties: $item->customProperties ?? ($row->custom_properties ?? []),
                        );
                    }

                    if ($item->updateFocalPoint) {
                        $previous = FocalPoint::fromNullable($row->focal_x, $row->focal_y);
                        $changed = $previous === null
                            ? $item->focalPoint !== null
                            : !$previous->equals($item->focalPoint);

                        if ($changed) {
                            $this->attachments->updateFocalPoint($row, $item->focalPoint);
                            $this->conversionGenerator->invalidateConversions($row);
                        }
                    }

                    continue;
                }

                if (isset($preparedBlobs[$position])) {
                    $meta = $preparedBlobs[$position];
                    $displayName = $item->name !== null && trim($item->name) !== ''
                        ? mb_substr(trim($item->name), 0, 255)
                        : $meta['name'];

                    $row = $this->attachments->create(
                        tenantId: $tenantId,
                        modelType: $modelType,
                        modelId: $modelId,
                        collection: $collection,
                        blobId: $meta['blob']->id,
                        name: $displayName,
                        fileName: $meta['fileName'],
                        mimeType: $meta['mime'],
                        sizeBytes: $meta['blob']->size_bytes,
                        width: $meta['width'],
                        height: $meta['height'],
                        focalPoint: $item->focalPoint,
                        sortOrder: $position,
                        customProperties: $item->customProperties ?? [],
                    );

                    $this->blobPins->pin($meta['blob']->id, self::PIN_OWNER_TYPE, self::pinReferenceKey($row->id));
                    $newlyCreated[] = $row;

                    continue;
                }

                if (isset($preparedInputs[$position])) {
                    $prepared = $preparedInputs[$position];
                    $displayName = $item->name !== null && trim($item->name) !== ''
                        ? mb_substr(trim($item->name), 0, 255)
                        : $this->mimeInspector->displayNameFromFileName($prepared['fileName']);

                    $row = $this->attachments->create(
                        tenantId: $tenantId,
                        modelType: $modelType,
                        modelId: $modelId,
                        collection: $collection,
                        blobId: $prepared['blob']->id,
                        name: $displayName,
                        fileName: $prepared['fileName'],
                        mimeType: $prepared['mime'],
                        sizeBytes: $prepared['blob']->sizeBytes,
                        width: $prepared['width'],
                        height: $prepared['height'],
                        focalPoint: $item->focalPoint,
                        sortOrder: $position,
                        customProperties: $item->customProperties ?? [],
                    );

                    $this->blobPins->pin($prepared['blob']->id, self::PIN_OWNER_TYPE, self::pinReferenceKey($row->id));
                    $newlyCreated[] = $row;
                }
            }
        });

        foreach ($newlyCreated as $createdRow) {
            $this->maybeAutoGenerateConversions($createdRow, $owner);
        }

        return $this->list($owner, $collection);
    }

    public function setFocalPoint(int|string $attachmentId, ?FocalPoint $focalPoint): MediaAttachmentSnapshot
    {
        $attachment = $this->database->transaction(function () use ($attachmentId, $focalPoint): MediaAttachment {
            $row = $this->attachments->findForUpdate(
                id: $attachmentId,
                tenantId: $this->currentTenantId(),
                enforceTenant: $this->shouldEnforceTenant(),
            ) ?? throw AttachmentNotFoundException::forId($attachmentId);

            $previous = FocalPoint::fromNullable($row->focal_x, $row->focal_y);
            $changed = $previous === null ? $focalPoint !== null : !$previous->equals($focalPoint);

            if ($changed) {
                $this->attachments->updateFocalPoint($row, $focalPoint);
                $this->conversionGenerator->invalidateConversions($row);
            }

            return $row;
        });

        return $this->reloadSnapshot($attachment);
    }

    public function updateProperties(int|string $attachmentId, array $customProperties, ?string $name = null): MediaAttachmentSnapshot
    {
        $attachment = $this->database->transaction(function () use ($attachmentId, $customProperties, $name): MediaAttachment {
            $row = $this->attachments->findForUpdate(
                id: $attachmentId,
                tenantId: $this->currentTenantId(),
                enforceTenant: $this->shouldEnforceTenant(),
            ) ?? throw AttachmentNotFoundException::forId($attachmentId);

            $this->attachments->updateMetadata($row, $name, $customProperties);

            return $row;
        });

        return $this->reloadSnapshot($attachment);
    }

    public function detach(int|string $attachmentId): void
    {
        $this->database->transaction(function () use ($attachmentId): void {
            $row = $this->attachments->findForUpdate(
                id: $attachmentId,
                tenantId: $this->currentTenantId(),
                enforceTenant: $this->shouldEnforceTenant(),
            );

            if ($row === null) {
                return;
            }

            $this->detachModelInTransaction($row);
        });
    }

    public function clear(Model $owner, ?string $collection = null): int
    {
        if (!$owner->exists && $owner->getKey() === null) {
            return 0;
        }

        $modelType = $owner->getMorphClass();
        $modelId = $this->ownerKey($owner);

        return $this->database->transaction(function () use ($modelType, $modelId, $collection): int {
            if ($collection !== null) {
                $this->lockSlot($modelType, $modelId, $collection);
            }

            return $this->clearSlotInTransaction($modelType, $modelId, $collection);
        });
    }

    public function firstUrl(Model $owner, string $collection = 'default', ?string $conversion = null): ?string
    {
        $first = $this->first($owner, $collection);
        if ($first === null) {
            return $this->collectionDefinition($owner, $collection)?->fallbackUrlFor($conversion);
        }

        return $this->url($first->id, $conversion)
            ?? $this->collectionDefinition($owner, $collection)?->fallbackUrlFor($conversion);
    }

    public function firstTemporaryUrl(Model $owner, string $collection, DateTimeInterface $expiresAt, ?string $conversion = null): ?string
    {
        $first = $this->first($owner, $collection);
        if ($first === null) {
            return $this->collectionDefinition($owner, $collection)?->fallbackUrlFor($conversion);
        }

        return $this->temporaryUrl($first->id, $expiresAt, $conversion)
            ?? $this->collectionDefinition($owner, $collection)?->fallbackUrlFor($conversion);
    }

    public function url(int|string $attachmentId, ?string $conversion = null): ?string
    {
        $attachment = $this->attachments->findById(
            id: $attachmentId,
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
        );

        if ($attachment === null) {
            return null;
        }

        $context = $this->buildUrlContext($attachment, $conversion);

        return $context !== null ? $this->urlResolver->url($context) : null;
    }

    public function temporaryUrl(int|string $attachmentId, DateTimeInterface $expiresAt, ?string $conversion = null): ?string
    {
        $attachment = $this->attachments->findById(
            id: $attachmentId,
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
        );

        if ($attachment === null) {
            return null;
        }

        $context = $this->buildUrlContext($attachment, $conversion);

        return $context !== null ? $this->urlResolver->temporaryUrl($context, $expiresAt) : null;
    }

    public function responsiveImages(int|string $attachmentId, string $conversion): ResponsiveImageSet
    {
        $attachment = $this->attachments->findById(
            id: $attachmentId,
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
        );

        if ($attachment === null) {
            return new ResponsiveImageSet(src: null, urlsByWidth: []);
        }

        $focal = FocalPoint::fromNullable($attachment->focal_x, $attachment->focal_y);
        $focalCss = ($focal ?? FocalPoint::center())->cssPosition();
        $prefix = $conversion.'__w';
        $urlsByWidth = [];

        foreach ($attachment->conversions as $row) {
            if (!str_starts_with($row->conversion, $prefix)) {
                continue;
            }
            $width = $row->width ?? (int) substr($row->conversion, strlen($prefix));
            if ($width < 1 || !$row->blob instanceof Blob) {
                continue;
            }
            $resolved = $this->urlResolver->url(new MediaUrlContext(
                blob: BlobSnapshot::fromModel($row->blob),
                attachmentId: Identity::stringify($attachment->getKey()),
                fileName: $attachment->file_name,
                mimeType: $row->mime_type,
                encrypted: $row->blob->encryption_key_id !== null,
                storageVersion: $row->blob->storage_version,
                conversion: $row->conversion,
                focalPoint: $focal,
            ));
            if ($resolved !== null) {
                $urlsByWidth[$width] = $resolved;
            }
        }

        ksort($urlsByWidth);
        $src = $this->url($attachment->id, $conversion) ?? $this->url($attachment->id);

        return new ResponsiveImageSet(src: $src, urlsByWidth: $urlsByWidth, focalPointCss: $focalCss);
    }

    public function firstResponsiveImages(Model $owner, string $collection, string $conversion): ResponsiveImageSet
    {
        $first = $this->first($owner, $collection);
        if ($first === null) {
            $fallback = $this->collectionDefinition($owner, $collection)?->fallbackUrlFor($conversion);

            return new ResponsiveImageSet(src: $fallback, urlsByWidth: []);
        }

        return $this->responsiveImages($first->id, $conversion);
    }

    public function generateConversions(int|string $attachmentId, ?array $conversions = null, ?Model $owner = null): array
    {
        $attachment = $this->attachments->findById(
            id: $attachmentId,
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
        ) ?? throw AttachmentNotFoundException::forId($attachmentId);

        $sourceBlob = $attachment->blob;
        if (!$sourceBlob instanceof Blob) {
            throw BlobUnavailableException::forBlob($attachment->blob_id, BlobStatus::Deleted);
        }

        $registry = $this->collectConversions($owner);
        $specs = [];

        if ($conversions === null) {
            $specs = $registry->forCollection($attachment->collection);
        } else {
            foreach ($conversions as $name) {
                $spec = $registry->get($name);
                if ($spec !== null) {
                    $specs[] = $spec;
                }
            }
        }

        return $this->conversionGenerator->generate($attachment, $sourceBlob, $specs);
    }

    public function browseAssets(?AssetQuery $query = null): Page
    {
        $query ??= new AssetQuery;
        $rows = $this->attachments->queryLibraryAttachments(
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
            search: $query->search,
            mimeTypes: $query->mimeTypes,
            collection: $query->collection,
        );

        // Deduplicate by blob_id, keeping the newest attachment's metadata + total usage count.
        /** @var array<string, array{attachment: MediaAttachment, count: int}> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            if (!$row->blob instanceof Blob || !$row->blob->isIntact() || $row->blob->status !== BlobStatus::Committed) {
                continue;
            }
            $blobKey = Identity::stringify($row->blob_id);
            if (!isset($grouped[$blobKey])) {
                $grouped[$blobKey] = ['attachment' => $row, 'count' => 1];
            } else {
                $grouped[$blobKey]['count']++;
            }
        }

        $all = array_values($grouped);
        $offset = $this->decodeCursor($query->cursor);
        $slice = array_slice($all, $offset, $query->perPage);
        $hasMore = ($offset + $query->perPage) < count($all);
        $nextCursor = $hasMore ? $this->encodeCursor($offset + $query->perPage) : null;

        $items = [];
        foreach ($slice as $entry) {
            $items[] = $this->toAssetSnapshot($entry['attachment'], $entry['count']);
        }

        return new Page(items: $items, nextCursor: $nextCursor, scanned: count($all));
    }

    public function assetForBlob(int|string $blobId): ?MediaAssetSnapshot
    {
        $tenantId = $this->currentTenantId();
        $enforce = $this->shouldEnforceTenant();
        $latest = $this->attachments->latestForBlob($blobId, $tenantId, $enforce);
        if ($latest !== null && $latest->blob instanceof Blob && $latest->blob->isIntact()) {
            return $this->toAssetSnapshot($latest, 1);
        }

        $blobModel = $this->mediaOptions->blobModel();
        $blob = $blobModel::query()->whereKey($blobId)->first();
        if (!$blob instanceof Blob || !$blob->isIntact() || $blob->status !== BlobStatus::Committed) {
            return null;
        }
        if ($enforce && !$this->blobMatchesTenant($blob, $tenantId)) {
            return null;
        }

        $url = $this->urlResolver->url(new MediaUrlContext(
            blob: BlobSnapshot::fromModel($blob),
            attachmentId: null,
            fileName: $blob->sha256,
            mimeType: 'application/octet-stream',
            encrypted: $blob->encryption_key_id !== null,
            storageVersion: $blob->storage_version,
        ));

        return new MediaAssetSnapshot(
            blobId: Identity::stringify($blob->getKey()),
            sha256: $blob->sha256,
            name: substr($blob->sha256, 0, 12),
            fileName: $blob->sha256,
            mimeType: 'application/octet-stream',
            sizeBytes: $blob->size_bytes,
            width: null,
            height: null,
            url: $url,
            previewUrl: $url,
            attachmentCount: 0,
            latestAttachedAt: $blob->committed_at !== null
                ? CarbonImmutable::instance($blob->committed_at)
                : CarbonImmutable::now(),
        );
    }

    public static function pinReferenceKey(int|string $attachmentId): string
    {
        return 'attachment:'.Identity::stringify($attachmentId);
    }

    /**
     * @return array{blob: BlobSnapshot, fileName: string, mime: string, width: ?int, height: ?int}
     */
    private function stageAndCommitInput(
        MediaInput $input,
        string $collection,
        ?MediaCollectionDefinition $definition,
        ?string $tenantId,
        string $disk,
    ): array {
        $handle = $input->openStream();
        try {
            $staged = $this->contentStore->stage($handle);
        } finally {
            $input->releaseIfOwned($handle);
        }

        try {
            $fileName = $this->mimeInspector->sanitizeFileName($input->filename());
            $inspected = $this->mimeInspector->inspectFile($staged->path(), $input->declaredMimeType());

            $this->assertCollectionFileConstraints(
                collection: $collection,
                definition: $definition,
                mimeType: $inspected['mime'],
                sizeBytes: $staged->sizeBytes(),
            );

            $scope = $this->resolveBlobScope($tenantId);
            $this->scanStagedIfEnabled($staged->path(), $staged->sha256(), $staged->sizeBytes(), $inspected['mime'], $tenantId, $scope);

            $committed = $this->blobStore->commitStaged($staged, $scope, $disk);

            return [
                'blob' => $committed,
                'fileName' => $fileName,
                'mime' => $inspected['mime'],
                'width' => $inspected['width'],
                'height' => $inspected['height'],
            ];
        } finally {
            $staged->discard();
        }
    }

    private function resolveBlobScope(?string $tenantId): BlobScope
    {
        if ($this->mediaOptions->dedupScope->value === 'off') {
            return BlobScope::unshared();
        }

        if ($tenantId !== null) {
            return BlobScope::tenant($tenantId);
        }

        $nilStorageId = match ($this->idsOptions->strategy) {
            'bigint' => '0',
            'uuid7', 'uuid' => '00000000-0000-0000-0000-000000000000',
            default => '00000000000000000000000000',
        };

        return BlobScope::storage($nilStorageId);
    }

    /**
     * @return array{blob: Blob, name: string, fileName: string, mime: string, width: ?int, height: ?int}
     */
    private function inspectExistingBlob(
        int|string $blobId,
        ?string $tenantId,
        string $collection,
        ?MediaCollectionDefinition $definition,
        ?string $overrideFileName,
    ): array {
        $blobModel = $this->mediaOptions->blobModel();
        $blob = $blobModel::query()->whereKey($blobId)->first();

        if (!$blob instanceof Blob) {
            throw AttachmentNotFoundException::forBlob($blobId);
        }

        if ($this->shouldEnforceTenant() && !$this->blobMatchesTenant($blob, $tenantId)) {
            throw AttachmentNotFoundException::forBlob($blobId);
        }

        if (!$blob->isIntact() || !in_array($blob->status, [BlobStatus::Committed, BlobStatus::Tombstoned], true)) {
            throw BlobUnavailableException::forBlob($blob->id, $blob->status);
        }

        $latest = $this->attachments->latestForBlob($blob->id, $tenantId, $this->shouldEnforceTenant());
        $fileName = $overrideFileName !== null && trim($overrideFileName) !== ''
            ? $this->mimeInspector->sanitizeFileName($overrideFileName)
            : ($latest !== null ? $latest->file_name : substr($blob->sha256, 0, 16));
        $name = $latest !== null
            ? $latest->name
            : $this->mimeInspector->displayNameFromFileName($fileName);
        $mime = $latest?->mime_type;
        $width = $latest?->width;
        $height = $latest?->height;

        if ($mime === null) {
            $stream = $this->blobStore->read($blob->id);
            if (is_resource($stream)) {
                try {
                    $staged = $this->contentStore->stage($stream);
                    try {
                        $inspected = $this->mimeInspector->inspectFile($staged->path());
                        $mime = $inspected['mime'];
                        $width = $inspected['width'];
                        $height = $inspected['height'];
                    } finally {
                        $staged->discard();
                    }
                } finally {
                    fclose($stream);
                }
            } else {
                $mime = 'application/octet-stream';
            }
        }

        $this->assertCollectionFileConstraints(
            collection: $collection,
            definition: $definition,
            mimeType: $mime,
            sizeBytes: $blob->size_bytes,
        );

        return [
            'blob' => $blob,
            'name' => $name,
            'fileName' => $fileName,
            'mime' => $mime,
            'width' => $width,
            'height' => $height,
        ];
    }

    private function scanStagedIfEnabled(
        string $path,
        string $sha256,
        int $sizeBytes,
        string $detectedMime,
        ?string $tenantId,
        BlobScope $scope,
    ): void {
        if (!$this->mediaOptions->attachments->scanUploads || $this->resolveScanner === null) {
            return;
        }

        $scanner = ($this->resolveScanner)();
        if (!$scanner instanceof ContentScanner) {
            return;
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open staged media for security scanning.');
        }

        try {
            $result = $scanner->scan(new ScanInput(
                stream: $stream,
                revisionId: 'media-staging',
                blobId: 'media-staging',
                driveId: 'media',
                tenantId: $tenantId,
                scopeKey: $scope->key(),
                sha256: $sha256,
                size: $sizeBytes,
                detectedMime: $detectedMime,
                scannerVersion: $scanner->version(),
                policyVersion: 'media-v1',
                deadline: (new DateTimeImmutable)->modify('+60 seconds'),
            ));

            if ($result->verdict !== ScanVerdict::Clean) {
                throw InfectedMediaException::rejected($result->reason ?? $result->verdict->value);
            }
        } finally {
            fclose($stream);
        }
    }

    private function assertCollectionFileConstraints(
        string $collection,
        ?MediaCollectionDefinition $definition,
        string $mimeType,
        int $sizeBytes,
    ): void {
        if ($definition !== null && !$definition->acceptsMime($mimeType)) {
            throw MediaCollectionConstraintException::mimeTypeNotAllowed($collection, $mimeType);
        }

        $maxSize = $definition?->maxFileSizeBytes() ?? $this->mediaOptions->attachments->defaultMaxFileSize;
        if ($maxSize !== null && $sizeBytes > $maxSize) {
            throw MediaCollectionConstraintException::fileTooLarge($collection, $sizeBytes, $maxSize);
        }
    }

    private function resolveCollectionOrFail(Model $owner, string $collection): ?MediaCollectionDefinition
    {
        if ($collection === '' || strlen($collection) > 64 || preg_match('/^[a-z0-9][a-z0-9_.-]*$/D', $collection) !== 1) {
            throw MediaCollectionConstraintException::invalidCollection($collection);
        }

        $definition = $this->collectionDefinition($owner, $collection);

        if ($definition === null && $this->mediaOptions->attachments->strictCollections) {
            throw MediaCollectionConstraintException::invalidCollection($collection);
        }

        return $definition;
    }

    private function collectConversions(?Model $owner): MediaConversionRegistry
    {
        $registry = new MediaConversionRegistry;
        foreach ($this->mediaOptions->conversions->presets as $preset) {
            $registry->register($preset);
        }

        if ($owner instanceof HasMedia) {
            $owner->registerMediaConversions($registry);
        }

        return $registry;
    }

    private function maybeAutoGenerateConversions(MediaAttachment $attachment, Model $owner): void
    {
        if (!$this->mediaOptions->conversions->autoGenerateOnAttach) {
            return;
        }

        $specs = $this->collectConversions($owner)->forCollection($attachment->collection);
        if ($specs === []) {
            return;
        }

        $syncSpecs = [];
        $queuedNames = [];
        foreach ($specs as $spec) {
            if ($spec->isQueued()) {
                $queuedNames[] = $spec->name();
            } else {
                $syncSpecs[] = $spec;
            }
        }

        if ($syncSpecs !== []) {
            $attachment->loadMissing('blob');
            if ($attachment->blob instanceof Blob) {
                $this->conversionGenerator->generate($attachment, $attachment->blob, $syncSpecs);
            }
        }

        if ($queuedNames !== []) {
            $job = new GenerateAttachmentConversionsJob(
                attachmentId: Identity::stringify($attachment->getKey()),
                conversions: $queuedNames,
                ownerClass: $owner::class,
            );
            if ($this->mediaOptions->conversions->queue !== null) {
                $job->onQueue($this->mediaOptions->conversions->queue);
            }
            $this->dispatcher->dispatch($job);
        }
    }

    private function clearSlotInTransaction(string $modelType, int|string $modelId, ?string $collection): int
    {
        $rows = $this->attachments->listForOwner(
            modelType: $modelType,
            modelId: $modelId,
            collection: $collection,
            tenantId: $this->currentTenantId(),
            enforceTenant: $this->shouldEnforceTenant(),
        );

        foreach ($rows as $row) {
            $this->detachModelInTransaction($row);
        }

        return count($rows);
    }

    private function detachModelInTransaction(MediaAttachment $row): void
    {
        $this->conversionGenerator->deleteAllForAttachment($row);
        $this->blobPins->unpin($row->blob_id, self::PIN_OWNER_TYPE, self::pinReferenceKey($row->id));
        $this->attachments->delete($row);
    }

    private function reloadSnapshot(MediaAttachment $attachment): MediaAttachmentSnapshot
    {
        $fresh = $this->attachments->findById($attachment->id);

        return $this->toSnapshot($fresh ?? $attachment);
    }

    private function toSnapshot(MediaAttachment $attachment): MediaAttachmentSnapshot
    {
        $focal = FocalPoint::fromNullable($attachment->focal_x, $attachment->focal_y);
        $url = null;
        if ($attachment->blob instanceof Blob) {
            $url = $this->urlResolver->url(new MediaUrlContext(
                blob: BlobSnapshot::fromModel($attachment->blob),
                attachmentId: Identity::stringify($attachment->getKey()),
                fileName: $attachment->file_name,
                mimeType: $attachment->mime_type,
                encrypted: $attachment->blob->encryption_key_id !== null,
                storageVersion: $attachment->blob->storage_version,
                conversion: null,
                focalPoint: $focal,
            ));
        }

        $conversionSnapshots = [];
        foreach ($attachment->conversions as $conversion) {
            $snapshot = $this->conversionGenerator->snapshotConversion($conversion, $attachment);
            $conversionSnapshots[$snapshot->conversion] = $snapshot;
        }

        return new MediaAttachmentSnapshot(
            id: Identity::stringify($attachment->getKey()),
            tenantId: $attachment->tenant_id !== null ? Identity::stringify($attachment->tenant_id) : null,
            modelType: $attachment->model_type,
            modelId: Identity::stringify($attachment->model_id),
            collection: $attachment->collection,
            blobId: Identity::stringify($attachment->blob_id),
            name: $attachment->name,
            fileName: $attachment->file_name,
            mimeType: $attachment->mime_type,
            sizeBytes: $attachment->size_bytes,
            width: $attachment->width,
            height: $attachment->height,
            focalPoint: $focal,
            sortOrder: $attachment->sort_order,
            customProperties: is_array($attachment->custom_properties) ? $attachment->custom_properties : [],
            url: $url,
            conversions: $conversionSnapshots,
            createdAt: $attachment->created_at !== null
                ? CarbonImmutable::instance($attachment->created_at)
                : CarbonImmutable::now(),
            updatedAt: $attachment->updated_at !== null
                ? CarbonImmutable::instance($attachment->updated_at)
                : CarbonImmutable::now(),
        );
    }

    private function toAssetSnapshot(MediaAttachment $attachment, int $attachmentCount): MediaAssetSnapshot
    {
        $snapshot = $this->toSnapshot($attachment);
        $blob = $attachment->blob;
        $sha256 = $blob instanceof Blob ? $blob->sha256 : '';
        $previewUrl = $snapshot->url('thumb') ?? $snapshot->url;

        return new MediaAssetSnapshot(
            blobId: $snapshot->blobId,
            sha256: $sha256,
            name: $snapshot->name,
            fileName: $snapshot->fileName,
            mimeType: $snapshot->mimeType,
            sizeBytes: $snapshot->sizeBytes,
            width: $snapshot->width,
            height: $snapshot->height,
            url: $snapshot->url,
            previewUrl: $previewUrl,
            attachmentCount: $attachmentCount,
            latestAttachedAt: $snapshot->createdAt,
        );
    }

    private function buildUrlContext(MediaAttachment $attachment, ?string $conversion): ?MediaUrlContext
    {
        $focal = FocalPoint::fromNullable($attachment->focal_x, $attachment->focal_y);

        if ($conversion !== null && $conversion !== '') {
            $matched = $attachment->conversions->first(
                static fn (MediaConversion $row): bool => $row->conversion === $conversion,
            );
            if ($matched instanceof MediaConversion && $matched->blob instanceof Blob) {
                return new MediaUrlContext(
                    blob: BlobSnapshot::fromModel($matched->blob),
                    attachmentId: Identity::stringify($attachment->getKey()),
                    fileName: $attachment->file_name,
                    mimeType: $matched->mime_type,
                    encrypted: $matched->blob->encryption_key_id !== null,
                    storageVersion: $matched->blob->storage_version,
                    conversion: $conversion,
                    focalPoint: $focal,
                );
            }
        }

        if (!$attachment->blob instanceof Blob) {
            return null;
        }

        return new MediaUrlContext(
            blob: BlobSnapshot::fromModel($attachment->blob),
            attachmentId: Identity::stringify($attachment->getKey()),
            fileName: $attachment->file_name,
            mimeType: $attachment->mime_type,
            encrypted: $attachment->blob->encryption_key_id !== null,
            storageVersion: $attachment->blob->storage_version,
            conversion: $conversion,
            focalPoint: $focal,
        );
    }

    private function lockSlot(string $modelType, int|string $modelId, string $collection): void
    {
        $this->database->advisoryLock('vaulter:media_slot:'.$modelType.':'.Identity::stringify($modelId).':'.$collection);
    }

    private function assertOwnerPersisted(Model $owner): void
    {
        $key = $owner->getKey();
        if (!$owner->exists || (!is_int($key) && !is_string($key)) || $key === '') {
            throw new InvalidArgumentException('[Vaulter] Media can only be attached to a persisted Eloquent model with a primary key.');
        }
    }

    private function ownerKey(Model $owner): int|string
    {
        $key = $owner->getKey();
        if (!is_int($key) && !is_string($key)) {
            throw new InvalidArgumentException('[Vaulter] Host model must have an integer or string primary key.');
        }

        return $key;
    }

    private function shouldEnforceTenant(): bool
    {
        return $this->tenancyOptions->enabled && !$this->tenancyBypass->active();
    }

    private function currentTenantId(): ?string
    {
        if (!$this->shouldEnforceTenant()) {
            return null;
        }

        $resolved = $this->container->make(TenantResolver::class)->current();

        return $resolved !== null ? Identity::stringify($resolved) : null;
    }

    private function blobMatchesTenant(Blob $blob, ?string $tenantId): bool
    {
        $blobTenant = $blob->tenant_id !== null ? Identity::stringify($blob->tenant_id) : null;

        return $blobTenant === $tenantId;
    }

    private function encodeCursor(int $offset): string
    {
        return rtrim(strtr(base64_encode('o:'.$offset), '+/', '-_'), '=');
    }

    private function decodeCursor(?string $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (!is_string($decoded) || !str_starts_with($decoded, 'o:')) {
            return 0;
        }

        $value = substr($decoded, 2);

        return ctype_digit($value) ? (int) $value : 0;
    }
}
