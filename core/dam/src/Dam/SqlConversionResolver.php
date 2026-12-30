<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Dam;

use FlexCMS\Dam\Contracts\AssetConversionResolver;
use FlexCMS\Dam\Data\AssetConversionRecord;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * SQL-backed lookup over `med_conversions` for ready derivatives matching a `specHash`.
 */
final readonly class SqlConversionResolver implements AssetConversionResolver
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function findReady(
        ExecutionContext $ctx,
        string $fileId,
        int $sourceVersion,
        string $specHash,
    ): ?AssetConversionRecord {
        $workspaceScope = $ctx->scope->scopeType.':'.$ctx->scope->scopeId;
        $normalizedHash = strtolower(trim($specHash));
        if ($normalizedHash === '') {
            return null;
        }

        $row = $this->connection->table('med_conversions')
            ->where('workspace_scope', $workspaceScope)
            ->where('file_id', $fileId)
            ->where('source_version', $sourceVersion)
            ->where('state', 'ready')
            ->where(static function (Builder $q) use ($normalizedHash): void {
                $q->where('profile_key', $normalizedHash)
                    ->orWhere('profile_digest', 'like', $normalizedHash.'%');
            })
            ->whereNotNull('blob_id')
            ->first();

        if (! $row instanceof stdClass) {
            return null;
        }

        $blobId = is_string($row->blob_id ?? null) ? $row->blob_id : '';
        $mimeType = is_string($row->mime_type ?? null) ? $row->mime_type : '';
        $sizeBytes = isset($row->size_bytes) && is_numeric($row->size_bytes) ? (int) $row->size_bytes : 0;

        if ($blobId === '' || $mimeType === '' || $sizeBytes <= 0) {
            return null;
        }

        return new AssetConversionRecord(
            blobId: $blobId,
            mimeType: $mimeType,
            sizeBytes: $sizeBytes,
            width: isset($row->width) && is_numeric($row->width) ? (int) $row->width : null,
            height: isset($row->height) && is_numeric($row->height) ? (int) $row->height : null,
        );
    }
}
