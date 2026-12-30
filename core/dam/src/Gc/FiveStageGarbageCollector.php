<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Gc;

use FlexCMS\Dam\Contracts\DeletionBlocker;
use FlexCMS\Dam\Dam\SqlAssetManager;
use FlexCMS\Dam\Data\GcReport;
use FlexCMS\Foundation\Audit\Contracts\AuditLogger;
use FlexCMS\Foundation\Audit\Data\AuditEntry;
use FlexCMS\Foundation\Audit\Enums\ActorType;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;
use stdClass;
use Tenant\Enums\IsolationMode;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobReconciler;
use Vaulter\Media\Contracts\Cas\BlobPins;

/**
 * 5-stage Media/DAM garbage collector (K06 / 03-media-dam.md):
 * 1. Select soft-deleted `med_files` past grace period with zero `med_relations` (`FOR UPDATE SKIP LOCKED` on PG)
 * 2. Pre-check via `DeletionBlocker` (aggregates `AssetUsageProvider`s such as `cms_med_placements`)
 * 3. Release pins via `BlobPins::releaseOwner('corex.media.file', ...)` and remove unblocked metadata rows
 * 4. Reconcile ref_count cache + run Vaulter `BlobGarbageCollector::collect()` (2-phase SERIALIZABLE mark+sweep)
 * 5. Record audit entry and return `GcReport`
 */
final readonly class FiveStageGarbageCollector
{
    public function __construct(
        private ConnectionInterface $connection,
        private VaulterDatabase $vaulterDatabase,
        private BlobPins $blobPins,
        private BlobGarbageCollector $blobGc,
        private DeletionBlocker $deletionBlocker,
        private ClockInterface $clock,
        private ?BlobReconciler $reconciler = null,
        private ?AuditLogger $auditLogger = null,
    ) {}

    public function run(int $graceHours = 0, bool $dryRun = false, int $batchSize = 100): GcReport
    {
        $cutoff = $this->clock->now()->modify(sprintf('-%d hours', max(0, $graceHours)));
        $boundedBatch = max(1, min(1000, $batchSize));
        $blockedFileIds = [];
        $releasedFileIds = [];
        $scanned = 0;

        /** @var list<stdClass> $candidates */
        $candidates = $this->vaulterDatabase->transaction(function () use ($cutoff, $boundedBatch, $dryRun, &$scanned, &$blockedFileIds, &$releasedFileIds): array {
            $query = $this->connection->table('med_files as f')
                ->whereNotNull('f.deleted_at')
                ->where('f.deleted_at', '<=', $cutoff)
                ->whereNotExists(static function (Builder $sub): void {
                    $sub->selectRaw('1')
                        ->from('med_relations as r')
                        ->whereColumn('r.file_id', 'f.id');
                })
                ->orderBy('f.deleted_at')
                ->limit($boundedBatch);

            if ($this->connection instanceof Connection && $this->connection->getDriverName() === 'pgsql') {
                $query->lock('for update skip locked');
            }

            /** @var list<stdClass> $rows */
            $rows = $query->get([
                'f.id',
                'f.installation_id',
                'f.scope_type',
                'f.scope_id',
                'f.account_id',
                'f.blob_id',
            ])->all();

            $scanned = count($rows);
            $releasable = [];

            foreach ($rows as $row) {
                $fileId = is_string($row->id ?? null) ? $row->id : '';
                $installationId = is_string($row->installation_id ?? null) ? $row->installation_id : '';
                $scopeType = is_string($row->scope_type ?? null) ? $row->scope_type : 'site';
                $scopeId = is_string($row->scope_id ?? null) ? $row->scope_id : '';
                $tenantId = is_string($row->account_id ?? null) && $row->account_id !== '' ? $row->account_id : $scopeId;

                if ($installationId !== '' && $scopeId !== '') {
                    $ctx = new ExecutionContext(
                        installationId: $installationId,
                        tenantId: $tenantId,
                        isolationMode: IsolationMode::Single,
                        scope: new ScopeDimension($tenantId, $scopeType, $scopeId),
                        locale: 'en',
                        channel: 'gc',
                        restoreEpoch: str_repeat('0', 64),
                        appId: ExecutionContext::defaultAppIdForInstallation($installationId),
                    );
                    $reasons = $this->deletionBlocker->blockingReasons($ctx, $fileId);
                    if ($reasons !== []) {
                        $blockedFileIds[] = $fileId;

                        continue;
                    }
                }

                $releasable[] = $fileId;
            }

            if (! $dryRun && $releasable !== []) {
                $this->blobPins->releaseOwner(
                    SqlAssetManager::PIN_OWNER_TYPE,
                    static fn (): array => $releasable,
                );
                $this->connection->table('med_file_tags')->whereIn('file_id', $releasable)->delete();
                $this->connection->table('med_conversions')->whereIn('file_id', $releasable)->delete();
                $this->connection->table('med_operations')->whereIn('file_id', $releasable)->delete();
                $this->connection->table('med_files')->whereIn('id', $releasable)->delete();
                $releasedFileIds = $releasable;
            } elseif ($dryRun) {
                $releasedFileIds = $releasable;
            }

            return $rows;
        });

        $tombstonedBlobs = 0;
        $sweptBlobs = 0;

        if (! $dryRun) {
            if ($this->reconciler instanceof BlobReconciler) {
                $this->reconciler->reconcile();
            }
            $gcResult = $this->blobGc->collect(graceHours: $graceHours);
            $tombstonedBlobs = $gcResult['tombstoned'];
            $sweptBlobs = $gcResult['swept'];
        }

        if ($this->auditLogger instanceof AuditLogger) {
            $this->auditLogger->record(new AuditEntry(
                action: 'media.gc.five_stage',
                actorType: ActorType::System,
                actorId: 'corex.media.gc',
                entityType: 'corex.media',
                entityId: 'gc',
                changes: JsonDocuments::capture([
                    'scanned' => count($candidates),
                    'blockedCount' => count($blockedFileIds),
                    'releasedCount' => count($releasedFileIds),
                    'tombstonedBlobs' => $tombstonedBlobs,
                    'sweptBlobs' => $sweptBlobs,
                    'dryRun' => $dryRun,
                ]),
                context: JsonDocuments::capture([
                    'graceHours' => $graceHours,
                    'batchSize' => $boundedBatch,
                ]),
                occurredAt: $this->clock->now(),
                workspaceId: null,
            ));
        }

        return new GcReport(
            scanned: $scanned,
            blockedFileIds: $blockedFileIds,
            releasedFileIds: $releasedFileIds,
            tombstonedBlobs: $tombstonedBlobs,
            sweptBlobs: $sweptBlobs,
            dryRun: $dryRun,
        );
    }
}
