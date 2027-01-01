<?php

declare(strict_types=1);

namespace Flex\Dam\Dam;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Contracts\ImageProcessor;
use Flex\Dam\Data\AssetPage;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetStatus;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Dam\Exceptions\MediaNotFoundException;
use Flex\Dam\Exceptions\MediaRevokedException;
use Flex\Dam\Exceptions\MediaSecurityException;
use Flex\Dam\Security\SvgSanitizer;
use Flex\Dam\Security\UploadSecurityInspector;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Enums\Cas\ScanVerdict;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

/**
 * Clean-slate DAM implementation over read-only Vaulter CAS (`v_blobs`, `v_blob_references`).
 * Flex owns `med_*` metadata rows; Vaulter owns every byte and its liveness pins.
 */
final readonly class SqlAssetManager implements AssetManager
{
    public const string PIN_OWNER_TYPE = 'flex.media.file';

    /** @var list<string> */
    private const array RASTER_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];

    public function __construct(
        private ConnectionInterface $connection,
        private VaulterDatabase $vaulterDatabase,
        private BlobStore $blobStore,
        private BlobPins $blobPins,
        private UploadSecurityInspector $inspector,
        private SvgSanitizer $svgSanitizer,
        private ImageProcessor $imageProcessor,
        private ClockInterface $clock,
        private ?ContentScanner $contentScanner = null,
        private bool $scanOnUpload = false,
        private int $maxUploadBytes = 10_485_760,
    ) {}

    public function upload(ExecutionContext $ctx, AssetUpload $upload): AssetRecord
    {
        $this->inspector->assertSafeFilename($upload->originalName);

        $bytes = $upload->bytes;
        $size = strlen($bytes);
        if ($size < 1 || $size > $this->maxUploadBytes) {
            throw new MediaSecurityException('invalid_size', 422, 'Upload size is out of allowed bounds.');
        }

        $mimeType = $this->inspector->detectMimeType($bytes, $upload->declaredMimeType);
        $this->inspector->assertNotPolyglot($bytes, $mimeType);

        $width = null;
        $height = null;

        if ($mimeType === SvgSanitizer::MIME_TYPE) {
            $bytes = $this->svgSanitizer->sanitize($bytes, hasUploadSvgPermission: $upload->hasSvgPermission);
            $size = strlen($bytes);
        } elseif (in_array($mimeType, self::RASTER_MIMES, true)) {
            $probe = $this->imageProcessor->probe($bytes);
            $width = $probe->width;
            $height = $probe->height;
            $mimeType = $probe->mimeType;
        }

        $focalX = $this->clampFocal($upload->focalX);
        $focalY = $this->clampFocal($upload->focalY);
        $checksum = hash('sha256', $bytes);
        $requestKey = $this->normalizeRequestKey($upload->requestKey);
        $requestDigest = hash('sha256', $requestKey."\0".$checksum."\0".$upload->kind);

        $existing = $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('account_id', $ctx->tenantId)
            ->where('scope_type', $ctx->scope->scopeType)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('request_key', $requestKey)
            ->first();

        if ($existing instanceof stdClass) {
            $existingDigest = is_string($existing->request_digest ?? null) ? $existing->request_digest : '';
            if ($existingDigest !== '' && ! hash_equals($existingDigest, $requestDigest)) {
                throw new MediaSecurityException(
                    'idempotency_conflict',
                    409,
                    'Upload request_key was already used with a different payload.',
                );
            }

            return $this->hydrate($existing);
        }

        if ($this->scanOnUpload && $this->contentScanner instanceof ContentScanner) {
            $this->scanBytes($ctx, $bytes, $checksum, $size);
        }

        $id = (string) Str::uuid7();
        $shortId = $this->generateShortId($ctx->installationId, $ctx->scope->scopeId);
        $slug = $this->slugifyFilename($upload->originalName);
        $title = $upload->title !== '' ? $upload->title : pathinfo($upload->originalName, PATHINFO_FILENAME);
        $now = $this->clock->now();
        $workspaceScope = $ctx->scope->scopeType.':'.$ctx->scope->scopeId;

        $this->vaulterDatabase->transaction(function () use (
            $ctx,
            $upload,
            $id,
            $shortId,
            $slug,
            $title,
            $requestKey,
            $requestDigest,
            $checksum,
            $mimeType,
            $size,
            $width,
            $height,
            $focalX,
            $focalY,
            $bytes,
            $now,
            $workspaceScope,
        ): void {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                throw new MediaSecurityException('stream_error', 500, 'Unable to allocate temporary upload stream.');
            }
            try {
                fwrite($stream, $bytes);
                rewind($stream);
                $blob = $this->blobStore->commit($stream, BlobScope::tenant($ctx->tenantId));
            } finally {
                fclose($stream);
            }

            if ($blob->status !== BlobStatus::Committed || ! $blob->intact || ! hash_equals($blob->sha256, $checksum)) {
                throw new MediaSecurityException('blob_integrity_failed', 500, 'Committed Vaulter blob failed integrity check.');
            }

            $this->connection->table('med_files')->insert([
                'id' => $id,
                'installation_id' => $ctx->installationId,
                'scope_type' => $ctx->scope->scopeType,
                'scope_id' => $ctx->scope->scopeId,
                'folder_id' => $upload->folderId,
                'short_id' => $shortId,
                'slug' => $slug,
                'request_key' => $requestKey,
                'request_digest' => $requestDigest,
                'state' => 'ready',
                'account_id' => $ctx->tenantId,
                'account_incarnation' => 'v2',
                'workspace_scope' => $workspaceScope,
                'blob_id' => $blob->id,
                'mime_type' => $mimeType,
                'kind' => $upload->kind,
                'size_bytes' => $size,
                'sha256' => $checksum,
                'width' => $width,
                'height' => $height,
                'focal_x' => sprintf('%.4f', $focalX),
                'focal_y' => sprintf('%.4f', $focalY),
                'visibility' => $upload->visibility->value,
                'status' => AssetStatus::Active->value,
                'alt_default' => $upload->altDefault,
                'title' => $title,
                'uploaded_actor_kind' => 'user',
                'uploaded_actor_id' => $upload->uploadedBy,
                'uploaded_by' => $upload->uploadedBy,
                'workspace_scope_key' => $ctx->scope->scopeId,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($this->connection instanceof Connection && $this->connection->getDriverName() === 'pgsql') {
                $this->connection->statement(
                    "UPDATE med_files SET search_tsv = to_tsvector('simple', ?) WHERE id = ?",
                    [trim($title.' '.$slug.' '.$upload->altDefault), $id],
                );
            }

            // Lock order invariant: owner row inserted before Vaulter acquires the blob lock.
            $this->blobPins->pin($blob->id, self::PIN_OWNER_TYPE, $id);
        });

        if ($upload->tagSlugs !== []) {
            return $this->tag($ctx, $id, $upload->tagSlugs);
        }

        return $this->requireAsset($ctx, $id);
    }

    public function find(ExecutionContext $ctx, string $fileId): ?AssetRecord
    {
        $row = $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('account_id', $ctx->tenantId)
            ->where('scope_type', $ctx->scope->scopeType)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('id', $fileId)
            ->first();

        return $row instanceof stdClass ? $this->hydrateWithTags($row) : null;
    }

    public function findByShortId(ExecutionContext $ctx, string $shortId): ?AssetRecord
    {
        $row = $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('account_id', $ctx->tenantId)
            ->where('scope_type', $ctx->scope->scopeType)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('short_id', $shortId)
            ->first();

        return $row instanceof stdClass ? $this->hydrateWithTags($row) : null;
    }

    public function findBySlug(ExecutionContext $ctx, string $slug, ?string $ext = null): ?AssetRecord
    {
        $rows = $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('account_id', $ctx->tenantId)
            ->where('scope_type', $ctx->scope->scopeType)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('slug', $slug)
            ->whereNull('deleted_at')
            ->orderByDesc('version')
            ->get();

        foreach ($rows as $row) {
            $asset = $this->hydrate($row);
            if ($ext === null || $asset->extension() === strtolower($ext)) {
                return $this->hydrateWithTags($row);
            }
        }

        return null;
    }

    public function list(ExecutionContext $ctx, ?string $folderId = null, ?string $search = null, ?string $after = null, int $limit = 50): AssetPage
    {
        $boundedLimit = max(1, min(100, $limit));
        $query = $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_type', $ctx->scope->scopeType)
            ->where('scope_id', $ctx->scope->scopeId)
            ->whereNull('deleted_at');

        if ($folderId !== null) {
            $query->where('folder_id', $folderId);
        }
        if ($after !== null && $after !== '') {
            $query->where('id', '>', $after);
        }
        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            if ($this->connection instanceof Connection && $this->connection->getDriverName() === 'pgsql') {
                $query->where(static function (Builder $q) use ($term): void {
                    $q->whereRaw("search_tsv @@ plainto_tsquery('simple', ?)", [$term])
                        ->orWhere('title', 'ilike', '%'.$term.'%')
                        ->orWhere('slug', 'ilike', '%'.$term.'%');
                });
            } else {
                $query->where(static function (Builder $q) use ($term): void {
                    $q->where('title', 'like', '%'.$term.'%')
                        ->orWhere('slug', 'like', '%'.$term.'%');
                });
            }
        }

        $rows = $query->orderBy('id')->limit($boundedLimit + 1)->get();
        $items = [];
        $nextCursor = null;

        foreach ($rows as $row) {
            if (count($items) >= $boundedLimit) {
                $nextCursor = $items[count($items) - 1]->id;
                break;
            }
            $items[] = $this->hydrateWithTags($row);
        }

        return new AssetPage($items, $nextCursor);
    }

    public function move(ExecutionContext $ctx, string $fileId, ?string $folderId): AssetRecord
    {
        $this->requireAsset($ctx, $fileId);
        $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('id', $fileId)
            ->update([
                'folder_id' => $folderId,
                'updated_at' => $this->clock->now(),
            ]);

        return $this->requireAsset($ctx, $fileId);
    }

    /** @param list<string> $tagSlugs */
    public function tag(ExecutionContext $ctx, string $fileId, array $tagSlugs): AssetRecord
    {
        $this->requireAsset($ctx, $fileId);

        $this->connection->transaction(function () use ($ctx, $fileId, $tagSlugs): void {
            $this->connection->table('med_file_tags')->where('file_id', $fileId)->delete();
            foreach (array_values(array_unique($tagSlugs)) as $rawSlug) {
                $slug = Str::slug($rawSlug);
                if ($slug === '') {
                    continue;
                }
                $existing = $this->connection->table('med_tags')
                    ->where('installation_id', $ctx->installationId)
                    ->where('scope_id', $ctx->scope->scopeId)
                    ->where('slug', $slug)
                    ->first();
                if ($existing instanceof stdClass && is_string($existing->id ?? null)) {
                    $tagId = $existing->id;
                } else {
                    $tagId = (string) Str::uuid7();
                    $this->connection->table('med_tags')->insert([
                        'id' => $tagId,
                        'installation_id' => $ctx->installationId,
                        'scope_id' => $ctx->scope->scopeId,
                        'slug' => $slug,
                        'label' => $rawSlug,
                    ]);
                }
                $this->connection->table('med_file_tags')->insert([
                    'file_id' => $fileId,
                    'tag_id' => $tagId,
                ]);
            }
        });

        return $this->requireAsset($ctx, $fileId);
    }

    public function lockForUse(ExecutionContext $ctx, array $fileIds, ConnectionInterface $transaction): void
    {
        if ($transaction !== $this->connection || $transaction->transactionLevel() === 0) {
            throw new \LogicException('Assets must be locked in the calling transaction.');
        }

        $ids = array_unique($fileIds);
        $locked = $transaction->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('account_id', $ctx->tenantId)
            ->where('scope_type', $ctx->scope->scopeType)
            ->where('scope_id', $ctx->scope->scopeId)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->sharedLock()
            ->get(['id']);

        if ($locked->count() !== count($ids)) {
            throw new MediaNotFoundException;
        }
    }

    public function setFocalPoint(ExecutionContext $ctx, string $fileId, float $focalX, float $focalY): AssetRecord
    {
        $this->requireAsset($ctx, $fileId);
        $fx = $this->clampFocal($focalX);
        $fy = $this->clampFocal($focalY);

        $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('id', $fileId)
            ->update([
                'focal_x' => sprintf('%.4f', $fx),
                'focal_y' => sprintf('%.4f', $fy),
                'updated_at' => $this->clock->now(),
            ]);

        return $this->requireAsset($ctx, $fileId);
    }

    public function setVisibility(ExecutionContext $ctx, string $fileId, AssetVisibility $visibility): AssetRecord
    {
        $this->requireAsset($ctx, $fileId);
        $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('id', $fileId)
            ->update([
                'visibility' => $visibility->value,
                'updated_at' => $this->clock->now(),
            ]);

        return $this->requireAsset($ctx, $fileId);
    }

    public function delete(ExecutionContext $ctx, string $fileId): bool
    {
        $updated = $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('id', $fileId)
            ->whereNull('deleted_at')
            ->update([
                'deleted_at' => $this->clock->now(),
                'updated_at' => $this->clock->now(),
            ]);

        return $updated > 0;
    }

    public function restore(ExecutionContext $ctx, string $fileId): AssetRecord
    {
        $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('id', $fileId)
            ->update([
                'deleted_at' => null,
                'updated_at' => $this->clock->now(),
            ]);

        return $this->requireAsset($ctx, $fileId);
    }

    public function isRevoked(ExecutionContext $ctx, string $fileId): bool
    {
        $tombstoned = $this->connection->table('med_tombstones')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_type', $ctx->scope->scopeType)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('file_id', $fileId)
            ->exists();

        if ($tombstoned) {
            return true;
        }

        $row = $this->connection->table('med_files')
            ->where('installation_id', $ctx->installationId)
            ->where('scope_id', $ctx->scope->scopeId)
            ->where('id', $fileId)
            ->first(['status', 'revoked_at']);

        if (! $row instanceof stdClass) {
            return false;
        }

        return ($row->status ?? null) === AssetStatus::Revoked->value || ($row->revoked_at ?? null) !== null;
    }

    /** @return resource */
    public function openReadStream(ExecutionContext $ctx, string $fileId): mixed
    {
        if ($this->isRevoked($ctx, $fileId)) {
            throw new MediaRevokedException($fileId);
        }

        $asset = $this->find($ctx, $fileId);
        if (! $asset instanceof AssetRecord || $asset->blobId === null) {
            throw new MediaNotFoundException;
        }

        $stream = $this->blobStore->read($asset->blobId);
        if (! is_resource($stream)) {
            throw new MediaNotFoundException('Blob bytes unavailable in Vaulter.');
        }

        return $stream;
    }

    public function blobExists(string $blobId): bool
    {
        $stream = $this->blobStore->read($blobId);
        if (! is_resource($stream)) {
            return false;
        }
        fclose($stream);

        return true;
    }

    public function blobStorageKey(string $blobId): ?string
    {
        $row = $this->connection->table('v_blobs')
            ->where('id', $blobId)
            ->where('status', BlobStatus::Committed->value)
            ->first(['storage_key']);

        return $row instanceof stdClass && is_string($row->storage_key ?? null) ? $row->storage_key : null;
    }

    private function requireAsset(ExecutionContext $ctx, string $fileId): AssetRecord
    {
        return $this->find($ctx, $fileId) ?? throw new MediaNotFoundException("Media asset '{$fileId}' not found.");
    }

    private function hydrateWithTags(stdClass $row): AssetRecord
    {
        $id = self::str($row->id);
        $tagRows = $this->connection->table('med_file_tags')
            ->join('med_tags', 'med_tags.id', '=', 'med_file_tags.tag_id')
            ->where('med_file_tags.file_id', $id)
            ->orderBy('med_tags.slug')
            ->get(['med_tags.slug']);

        $tags = [];
        foreach ($tagRows as $tagRow) {
            if (is_string($tagRow->slug ?? null)) {
                $tags[] = $tagRow->slug;
            }
        }

        return $this->hydrate($row, $tags);
    }

    /** @param list<string> $tags */
    private function hydrate(stdClass $row, array $tags = []): AssetRecord
    {
        return new AssetRecord(
            id: self::str($row->id),
            installationId: self::nullableStr($row->installation_id ?? null) ?? '',
            scopeType: self::nullableStr($row->scope_type ?? null) ?? 'site',
            scopeId: self::nullableStr($row->scope_id ?? null) ?? '',
            folderId: self::nullableStr($row->folder_id ?? null),
            shortId: self::nullableStr($row->short_id ?? null) ?? '',
            slug: self::nullableStr($row->slug ?? null) ?? '',
            blobId: self::nullableStr($row->blob_id ?? null),
            sha256: self::str($row->sha256),
            mimeType: self::str($row->mime_type),
            kind: self::str($row->kind),
            sizeBytes: self::int($row->size_bytes),
            width: isset($row->width) && is_numeric($row->width) ? (int) $row->width : null,
            height: isset($row->height) && is_numeric($row->height) ? (int) $row->height : null,
            focalX: isset($row->focal_x) && is_numeric($row->focal_x) ? (float) $row->focal_x : 0.5,
            focalY: isset($row->focal_y) && is_numeric($row->focal_y) ? (float) $row->focal_y : 0.5,
            visibility: AssetVisibility::tryFrom(self::nullableStr($row->visibility ?? null) ?? 'public') ?? AssetVisibility::Public,
            status: AssetStatus::tryFrom(self::nullableStr($row->status ?? null) ?? 'active') ?? AssetStatus::Active,
            altDefault: self::nullableStr($row->alt_default ?? null) ?? '',
            title: self::nullableStr($row->title ?? null) ?? '',
            version: max(1, self::int($row->version)),
            uploadedBy: self::nullableStr($row->uploaded_by ?? null),
            deletedAt: self::nullableDate($row->deleted_at ?? null),
            revokedAt: self::nullableDate($row->revoked_at ?? null),
            tags: $tags,
        );
    }

    private function scanBytes(ExecutionContext $ctx, string $bytes, string $sha256, int $size): void
    {
        if (! $this->contentScanner instanceof ContentScanner) {
            return;
        }
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new MediaSecurityException('stream_error', 500, 'Unable to open scan stream.');
        }
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $input = new ScanInput(
                stream: $stream,
                revisionId: 'upload',
                blobId: 'staging',
                driveId: $ctx->scope->scopeId,
                tenantId: $ctx->tenantId,
                scopeKey: BlobScope::tenant($ctx->tenantId)->key(),
                sha256: $sha256,
                size: $size,
                detectedMime: null,
                scannerVersion: $this->contentScanner->version(),
                policyVersion: '1',
                deadline: $this->clock->now()->modify('+60 seconds'),
            );
            $result = $this->contentScanner->scan($input);
            if ($result->verdict === ScanVerdict::Infected) {
                throw new MediaSecurityException('malware_detected', 422, 'Upload rejected by malware scanner.');
            }
            if ($result->verdict === ScanVerdict::Failed) {
                throw new MediaSecurityException('scan_failed', 503, 'Malware scan failed: '.($result->reason ?? 'unknown'));
            }
        } finally {
            fclose($stream);
        }
    }

    private function clampFocal(float $value): float
    {
        if ($value < 0.0 || $value > 1.0) {
            throw new MediaSecurityException('invalid_focal_point', 422, 'Focal point coordinates must be between 0.0 and 1.0.');
        }

        return round($value, 4);
    }

    private function normalizeRequestKey(string $rawKey): string
    {
        return preg_match('/\A[0-9a-f]{64}\z/D', $rawKey) === 1
            ? $rawKey
            : hash('sha256', $rawKey);
    }

    private function generateShortId(string $installationId, string $scopeId): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $bytes = random_bytes(12);
            $short = '';
            for ($i = 0; $i < 12; $i++) {
                $short .= $alphabet[ord($bytes[$i]) % 62];
            }
            $exists = $this->connection->table('med_files')
                ->where('installation_id', $installationId)
                ->where('scope_id', $scopeId)
                ->where('short_id', $short)
                ->exists();
            if (! $exists) {
                return $short;
            }
        }

        return substr(str_replace(['-', '_'], '', Str::random(16)), 0, 12);
    }

    private function slugifyFilename(string $originalName): string
    {
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        $slug = Str::slug($base);

        return $slug !== '' ? substr($slug, 0, 160) : 'asset';
    }

    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    private static function nullableStr(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int) $value : 0;
    }

    private static function nullableDate(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        }

        return null;
    }
}
