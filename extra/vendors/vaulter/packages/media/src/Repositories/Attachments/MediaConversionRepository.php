<?php

declare(strict_types=1);

namespace Vaulter\Media\Repositories\Attachments;

use Packman\Attributes\Internal;
use Vaulter\Media\Models\Attachments\MediaConversion;

/**
 * Persistence queries and mutations for `v_media_conversions`. Every write runs inside the caller's
 * `VaulterDatabase::transaction()` alongside `BlobPins` pinning/unpinning.
 */
#[Internal]
final readonly class MediaConversionRepository
{
    public function create(
        int|string $attachmentId,
        int|string $blobId,
        string $conversion,
        string $specHash,
        string $mimeType,
        int $sizeBytes,
        ?int $width,
        ?int $height,
    ): MediaConversion {
        $row = new MediaConversion;
        $row->forceFill([
            'attachment_id' => $attachmentId,
            'blob_id' => $blobId,
            'conversion' => $conversion,
            'spec_hash' => $specHash,
            'mime_type' => $mimeType,
            'size_bytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
        ]);
        $row->save();

        return $row;
    }

    /** @return list<MediaConversion> */
    public function listForAttachment(int|string $attachmentId): array
    {
        /** @var list<MediaConversion> $rows */
        $rows = MediaConversion::query()
            ->with('blob')
            ->where('attachment_id', $attachmentId)
            ->orderBy('conversion')
            ->get()
            ->all();

        return $rows;
    }

    public function findForAttachment(int|string $attachmentId, string $conversion): ?MediaConversion
    {
        return MediaConversion::query()
            ->with('blob')
            ->where('attachment_id', $attachmentId)
            ->where('conversion', $conversion)
            ->first();
    }

    /**
     * Find an already-materialized conversion with identical scoped `spec_hash` so we can reuse its
     * derived CAS blob without re-encoding.
     */
    public function findReusableBySpecHash(string $specHash): ?MediaConversion
    {
        return MediaConversion::query()
            ->with('blob')
            ->where('spec_hash', $specHash)
            ->orderByDesc('id')
            ->first();
    }

    public function delete(MediaConversion $conversion): void
    {
        $conversion->delete();
    }
}
