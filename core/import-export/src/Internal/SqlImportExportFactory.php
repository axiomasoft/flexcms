<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Internal;

use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\FieldSelection;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Foundation\Data\Enums\FieldUse;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Foundation\Storage\Contracts\TenantStorage;
use FlexCMS\ImportExport\Contracts\CancellationSignal;
use FlexCMS\ImportExport\Contracts\ExportSource;
use FlexCMS\ImportExport\Contracts\ImportExportFactory;
use FlexCMS\ImportExport\Contracts\RecordMapper;
use FlexCMS\ImportExport\Contracts\TransferSink;
use FlexCMS\ImportExport\Contracts\TransferSource;
use FlexCMS\ImportExport\Data\ConflictRule;
use FlexCMS\ImportExport\Data\Export\ExportCursor;
use FlexCMS\ImportExport\Data\Export\ExportManifest;
use FlexCMS\ImportExport\Data\ExportSession;
use FlexCMS\ImportExport\Data\ImportSession;
use FlexCMS\ImportExport\Data\MappingSnapshot;
use FlexCMS\ImportExport\Data\StepToken;
use FlexCMS\ImportExport\Data\TransferLimits;
use FlexCMS\ImportExport\Data\TransferRef;
use FlexCMS\ImportExport\Exceptions\SessionUnavailable;
use FlexCMS\ImportExport\Internal\Export\CanonicalExportCodec;
use FlexCMS\ImportExport\Internal\Export\CurrentExportSchema;
use FlexCMS\ImportExport\Internal\Export\DatabaseExportRunner;
use FlexCMS\ImportExport\Internal\Transfer\NeverCancelled;
use FlexCMS\ImportExport\Internal\Transfer\SqlTransferExecutor;
use FlexCMS\ImportExport\Internal\Transfer\SqlTransferResultReader;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Override;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class SqlImportExportFactory implements ImportExportFactory
{
    public function __construct(
        private DatabaseManager $database,
        private DataScopeAuthorizer $authorizer,
        private ClockInterface $clock,
        private TenantStorage $storage,
        private TransferLimits $limits,
        private SessionRuntime $runtime,
        private CurrentExportSchema $schema,
        private ?TransferReferences $references = null,
    ) {}

    #[Override]
    public function openImport(DataScope $scope, TransferRef $transfer, TransferSource $source, RecordMapper $mapper, TransferSink $target, MappingSnapshot $mapping, ConflictRule $conflicts, bool $dryRun = false, ?CancellationSignal $cancellation = null, ?TransferLimits $limits = null): ImportSession
    {
        $connection = $this->connection(scope: $scope, transfer: $transfer);
        $manifest = $source->describe($scope);

        if (! hash_equals($manifest->schemaHash, $mapping->schemaHash)) {
            throw new SessionUnavailable('The source and mapping schemas differ.');
        }

        $token = $this->open(
            connection: $connection,
            scope: $scope,
            transfer: $transfer,
            mode: $dryRun ? 'dryRun' : 'import',
            sourceHash: $manifest->sha256,
            mappingHash: $mapping->sha256,
            schemaHash: $manifest->schemaHash,
            sourceManifest: json_encode($manifest, JSON_THROW_ON_ERROR),
            mappingSnapshot: json_encode($mapping, JSON_THROW_ON_ERROR),
            requestIdentity: json_encode([$manifest, $mapping, $conflicts, $dryRun], JSON_THROW_ON_ERROR),
            stamp: $mapping->definition,
        );
        $cancellation ??= new NeverCancelled;

        $runtime = $this->runtime->forTransfer($transfer->id);

        return new ImportSession(
            runner: new SqlTransferExecutor(connection: $connection, source: $source, mapper: $mapper, target: $target, mapping: $mapping, conflictRule: $conflicts, limits: $this->effectiveLimits($limits), authorizer: $this->authorizer, clock: $this->clock, cancellation: $cancellation, runtime: $runtime, references: $this->references),
            transfer: $transfer,
            token: $token,
            results: new SqlTransferResultReader(connection: $connection, authorizer: $this->authorizer, runtime: $runtime, storage: $this->storage),
            cancellation: $cancellation,
        );
    }

    #[Override]
    public function openExport(DataScope $scope, TransferRef $transfer, ExportSource $source, ExportManifest $manifest, ExportCursor $cursor, ?CancellationSignal $cancellation = null, ?TransferLimits $limits = null): ExportSession
    {
        $connection = $this->connection(scope: $scope, transfer: $transfer);

        if ($manifest->snapshotMode !== 'coherent' || ! hash_equals($scope->restoreEpoch, $manifest->restoreEpoch)
            || $cursor->partNumber !== '0' || $cursor->rowOrdinal !== '0') {
            throw new SessionUnavailable('A coherent export under the current restore epoch is required.');
        }

        $this->schema->assertCurrent(scope: $scope, expected: $manifest->schemaHash, roster: $manifest->roster);
        $identity = json_encode([$manifest, $cursor], JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $identity);
        $token = $this->open(connection: $connection, scope: $scope, transfer: $transfer, mode: 'export', sourceHash: $hash, mappingHash: $hash, schemaHash: $manifest->schemaHash, sourceManifest: json_encode($manifest, JSON_THROW_ON_ERROR), mappingSnapshot: '{}', requestIdentity: $identity, stamp: JsonDocuments::map($manifest->roster));
        $cancellation ??= new NeverCancelled;

        $runtime = $this->runtime->forTransfer(transferId: $transfer->id, exportRequest: $identity);

        return new ExportSession(
            runner: new DatabaseExportRunner(connection: $connection, storage: $this->storage, source: $source, limits: $this->effectiveLimits($limits), codec: new CanonicalExportCodec, authorizer: $this->authorizer, cancellation: $cancellation, runtime: $runtime, references: $this->references, limitCaptureRows: $limits !== null, schema: $this->schema),
            transfer: $transfer,
            token: $token,
            results: new SqlTransferResultReader(connection: $connection, authorizer: $this->authorizer, runtime: $runtime, storage: $this->storage, schema: $this->schema),
            cancellation: $cancellation,
            manifest: $manifest,
            cursor: $cursor,
        );
    }

    private function effectiveLimits(?TransferLimits $requested): TransferLimits
    {
        if ($requested === null) {
            return $this->limits;
        }

        return new TransferLimits(
            maxFileBytes: min($this->limits->maxFileBytes, $requested->maxFileBytes),
            maxRecordBytes: min($this->limits->maxRecordBytes, $requested->maxRecordBytes),
            maxFields: min($this->limits->maxFields, $requested->maxFields),
            maxDepth: min($this->limits->maxDepth, $requested->maxDepth),
            batchRows: min($this->limits->batchRows, $requested->batchRows),
            maxErrors: min($this->limits->maxErrors, $requested->maxErrors),
            maxRuntimeSeconds: min($this->limits->maxRuntimeSeconds, $requested->maxRuntimeSeconds),
            maxMemoryMiB: min($this->limits->maxMemoryMiB, $requested->maxMemoryMiB),
        );
    }

    private function connection(DataScope $scope, TransferRef $transfer): Connection
    {
        $connection = $this->database->connection();
        $this->runtime->assertCurrent(connection: $connection, scope: $scope);

        if (! Str::isUuid($transfer->id)
            || ! $this->authorizer->authorize(scope: $scope, record: new RecordRef(entity: 'import-export.transfer', id: $transfer->id), fields: new FieldSelection([]), use: FieldUse::Write)->allowed) {
            throw new SessionUnavailable('The transfer session is unavailable under the current authority.');
        }

        return $connection;
    }

    /** @param array<string, mixed> $stamp */
    private function open(Connection $connection, DataScope $scope, TransferRef $transfer, string $mode, string $sourceHash, string $mappingHash, string $schemaHash, string $sourceManifest, string $mappingSnapshot, string $requestIdentity, array $stamp): StepToken
    {
        $requestHash = hash('sha256', $requestIdentity);
        $manifest = Value::map(json_decode($sourceManifest, true, 32, JSON_THROW_ON_ERROR));
        $manifest['_scope_hash'] = SessionIdentity::scopeHash($scope);
        $manifest['_request_hash'] = $requestHash;

        return $connection->transaction(function () use ($connection, $scope, $transfer, $mode, $sourceHash, $mappingHash, $schemaHash, $manifest, $mappingSnapshot, $requestHash, $stamp): StepToken {
            $this->runtime->assertCurrent(connection: $connection, scope: $scope);
            $this->references?->enlist(scope: $scope, connection: $connection, stamp: $stamp);
            $connection->table('xfer_jobs')->insertOrIgnore([
                'id' => $transfer->id,
                'source_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
                'source_hash' => $sourceHash,
                'mapping_snapshot' => $mappingSnapshot,
                'mapping_hash' => $mappingHash,
                'schema_hash' => $schemaHash,
                'restore_epoch' => $scope->restoreEpoch,
                'mode' => $mode,
                'state' => 'pending',
                'checkpoint_seq' => '0',
                'cursor' => '{"ordinal":"0","boundaryByteOffset":"0"}',
                'stats' => '{}',
                'claim_epoch' => '1',
                'created_at' => $this->clock->now(),
                'updated_at' => $this->clock->now(),
            ]);
            $job = $connection->table('xfer_jobs')->where('id', $transfer->id)->lockForUpdate()->first();

            if ($job === null) {
                throw new SessionUnavailable('The transfer session could not be persisted.');
            }

            SessionIdentity::assertScope(job: $job, scope: $scope);
            $stored = json_decode(Value::text($job->source_manifest), true, 32, JSON_THROW_ON_ERROR);

            if (! is_array($stored) || ($stored['_request_hash'] ?? null) !== $requestHash
                || ($stored['_scope_hash'] ?? null) !== $manifest['_scope_hash'] || $job->mode !== $mode) {
                throw new SessionUnavailable('The transfer identity is already bound to another request.');
            }

            return new StepToken(checkpointSequence: Value::text($job->checkpoint_seq), epoch: Value::text($job->claim_epoch), sourceHash: $sourceHash, mappingHash: $mappingHash, schemaHash: $schemaHash, restoreEpoch: $scope->restoreEpoch);
        });
    }
}
