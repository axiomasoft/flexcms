<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use Carbon\CarbonImmutable;
use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Conversions\ConversionDriver;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Data\Snapshots\MediaConversionSnapshot;
use Vaulter\Media\Data\Snapshots\MediaUrlContext;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\Models\Attachments\MediaAttachment;
use Vaulter\Media\Models\Attachments\MediaConversion;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Repositories\Attachments\MediaConversionRepository;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Support\Identity;

/**
 * Generates (or reuses via scoped `spec_hash` CAS dedup) derived conversions for an attachment,
 * committing derived bytes through {@see BlobStore} and pinning them under `owner_type = media.conversion`.
 */
#[Internal]
final readonly class MediaConversionGenerator
{
    public const string PIN_OWNER_TYPE = 'media.conversion';

    public function __construct(
        private BlobStore $blobStore,
        private BlobPins $blobPins,
        private ConversionDriver $driver,
        private MediaConversionRepository $conversions,
        private MediaUrlResolver $urlResolver,
        private VaulterDatabase $database,
    ) {}

    /**
     * Generate or reuse all given conversion specs (including expanded responsive widths).
     *
     * @param  list<ConversionSpec>                   $specs
     * @return array<string, MediaConversionSnapshot>
     */
    public function generate(MediaAttachment $attachment, Blob $sourceBlob, array $specs): array
    {
        $expanded = $this->expandSpecs($specs);
        if ($expanded === []) {
            return [];
        }

        $focalPoint = FocalPoint::fromNullable($attachment->focal_x, $attachment->focal_y);
        $results = [];

        foreach ($expanded as $spec) {
            if (!$spec->appliesToCollection($attachment->collection)) {
                continue;
            }

            $snapshot = $this->generateOne($attachment, $sourceBlob, $spec, $focalPoint);
            if ($snapshot !== null) {
                $results[$snapshot->conversion] = $snapshot;
            }
        }

        return $results;
    }

    /**
     * Delete and unpin every conversion of $attachment inside the caller's transaction.
     */
    public function deleteAllForAttachment(MediaAttachment $attachment): void
    {
        foreach ($this->conversions->listForAttachment($attachment->id) as $conversion) {
            $this->unpinAndDelete($conversion);
        }
    }

    /**
     * Delete and unpin conversions whose spec hash no longer matches the updated focal point
     * (or all conversions when $focalSpecs is null).
     *
     * @param list<string>|null $conversionNames null invalidates all conversions on the attachment
     */
    public function invalidateConversions(MediaAttachment $attachment, ?array $conversionNames = null): void
    {
        foreach ($this->conversions->listForAttachment($attachment->id) as $conversion) {
            if ($conversionNames === null || in_array($conversion->conversion, $conversionNames, true)) {
                $this->unpinAndDelete($conversion);
            }
        }
    }

    public function snapshotConversion(MediaConversion $conversion, MediaAttachment $attachment, ?Blob $blob = null): MediaConversionSnapshot
    {
        $resolvedBlob = $blob ?? $conversion->blob;
        $url = null;

        if ($resolvedBlob instanceof Blob) {
            $url = $this->urlResolver->url(new MediaUrlContext(
                blob: BlobSnapshot::fromModel($resolvedBlob),
                attachmentId: Identity::stringify($attachment->id),
                fileName: $attachment->file_name,
                mimeType: $conversion->mime_type,
                encrypted: $resolvedBlob->encryption_key_id !== null,
                storageVersion: $resolvedBlob->storage_version,
                conversion: $conversion->conversion,
                focalPoint: FocalPoint::fromNullable($attachment->focal_x, $attachment->focal_y),
            ));
        }

        return new MediaConversionSnapshot(
            id: Identity::stringify($conversion->id),
            attachmentId: Identity::stringify($conversion->attachment_id),
            blobId: Identity::stringify($conversion->blob_id),
            conversion: $conversion->conversion,
            specHash: $conversion->spec_hash,
            mimeType: $conversion->mime_type,
            sizeBytes: $conversion->size_bytes,
            width: $conversion->width,
            height: $conversion->height,
            url: $url,
            createdAt: $conversion->created_at !== null
                ? CarbonImmutable::instance($conversion->created_at)
                : CarbonImmutable::now(),
        );
    }

    public static function pinReferenceKey(int|string $conversionId): string
    {
        return 'conversion:'.Identity::stringify($conversionId);
    }

    private function generateOne(
        MediaAttachment $attachment,
        Blob $sourceBlob,
        ConversionSpec $spec,
        ?FocalPoint $focalPoint,
    ): ?MediaConversionSnapshot {
        $specHash = $spec->specHash($sourceBlob->scope_key, $sourceBlob->sha256, $focalPoint);

        // 1. Already up to date on this attachment.
        $existing = $this->conversions->findForAttachment($attachment->id, $spec->name());
        if ($existing !== null && $existing->spec_hash === $specHash && $existing->blob instanceof Blob
            && $existing->blob->isIntact() && $existing->blob->status === BlobStatus::Committed) {
            return $this->snapshotConversion($existing, $attachment, $existing->blob);
        }

        // 2. Zero-reencode CAS reuse: another attachment in the same scope already produced this exact spec_hash.
        $reusable = $this->conversions->findReusableBySpecHash($specHash);
        if ($reusable !== null && $reusable->blob instanceof Blob
            && $reusable->blob->isIntact()
            && $reusable->blob->scope_key === $sourceBlob->scope_key
            && $reusable->blob->status === BlobStatus::Committed) {
            try {
                $row = $this->persistConversionRow(
                    attachment: $attachment,
                    conversionName: $spec->name(),
                    blobId: $reusable->blob->id,
                    specHash: $specHash,
                    mimeType: $reusable->mime_type,
                    sizeBytes: $reusable->size_bytes,
                    width: $reusable->width,
                    height: $reusable->height,
                );

                return $this->snapshotConversion($row, $attachment, $reusable->blob);
            } catch (BlobUnavailableException) {
                // Fall through and regenerate if a concurrent sweep removed the candidate.
            }
        }

        // 3. Generate fresh variant outside DB transaction, commit to CAS, then persist + pin atomically.
        if (!$this->driver->supports($attachment->mime_type, $spec)) {
            return null;
        }

        $sourceStream = $this->blobStore->read($sourceBlob->id);
        if (!is_resource($sourceStream)) {
            return null;
        }

        $output = null;
        try {
            $output = $this->driver->convert($sourceStream, $attachment->mime_type, $spec, $focalPoint);
        } finally {
            fclose($sourceStream);
        }

        try {
            $scope = $this->scopeFromBlob($sourceBlob);
            $committed = $this->blobStore->commit($output->stream, $scope, $sourceBlob->disk);
            $mime = $output->mimeType;
            $width = $output->width;
            $height = $output->height;
        } finally {
            $output->close();
        }

        $row = $this->persistConversionRow(
            attachment: $attachment,
            conversionName: $spec->name(),
            blobId: $committed->id,
            specHash: $specHash,
            mimeType: $mime,
            sizeBytes: $committed->sizeBytes,
            width: $width,
            height: $height,
        );

        $row->load('blob');

        return $this->snapshotConversion($row, $attachment, $row->blob);
    }

    private function persistConversionRow(
        MediaAttachment $attachment,
        string $conversionName,
        int|string $blobId,
        string $specHash,
        string $mimeType,
        int $sizeBytes,
        ?int $width,
        ?int $height,
    ): MediaConversion {
        return $this->database->transaction(function () use (
            $attachment,
            $conversionName,
            $blobId,
            $specHash,
            $mimeType,
            $sizeBytes,
            $width,
            $height,
        ): MediaConversion {
            $existing = $this->conversions->findForAttachment($attachment->id, $conversionName);
            if ($existing !== null) {
                $this->unpinAndDelete($existing);
            }

            $created = $this->conversions->create(
                attachmentId: $attachment->id,
                blobId: $blobId,
                conversion: $conversionName,
                specHash: $specHash,
                mimeType: $mimeType,
                sizeBytes: $sizeBytes,
                width: $width,
                height: $height,
            );

            $this->blobPins->pin($blobId, self::PIN_OWNER_TYPE, self::pinReferenceKey($created->id));

            return $created;
        });
    }

    private function unpinAndDelete(MediaConversion $conversion): void
    {
        $this->blobPins->unpin(
            $conversion->blob_id,
            self::PIN_OWNER_TYPE,
            self::pinReferenceKey($conversion->id),
        );
        $this->conversions->delete($conversion);
    }

    /**
     * @param  list<ConversionSpec> $specs
     * @return list<ConversionSpec>
     */
    private function expandSpecs(array $specs): array
    {
        $expanded = [];
        foreach ($specs as $spec) {
            $expanded[] = $spec;
            foreach ($spec->responsiveWidthList() as $width) {
                $expanded[] = $spec->forResponsiveWidth($width);
            }
        }

        return $expanded;
    }

    private function scopeFromBlob(Blob $blob): BlobScope
    {
        if ($blob->dedup_scope === 'off') {
            return BlobScope::unshared();
        }

        if ($blob->tenant_id !== null) {
            return BlobScope::tenant(Identity::stringify($blob->tenant_id));
        }

        if ($blob->storage_id !== null) {
            return BlobScope::storage(Identity::stringify($blob->storage_id));
        }

        return BlobScope::unshared();
    }
}
