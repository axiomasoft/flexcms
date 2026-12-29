<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Postgres\Admission;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Binding\ClusterRouteResolver;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\DeleteIntent;
use Tenant\Postgres\Enums\ExportState;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\ArchiveUnverified;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\OriginalOperationMissing;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Exceptions\RetentionHistoryMissing;
use Tenant\Postgres\ExportIntent;
use Tenant\Postgres\ExportReceipt;
use Tenant\Postgres\ExportRef;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;
use Tenant\Postgres\Internal\Claim\OperationKeys;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\OperationRef;
use Throwable;

/** Export/verify/DROP sequence using original receipts and pinned DDL fencing. */
#[Internal]
final readonly class LifecycleJournal
{
    private LifecycleOperations $operations;

    private ClusterTargets $targets;

    private DualFence $fences;

    private ArchiveVerifier $archiveVerifier;

    /** @param Closure(object):void $verifyBinding Exact marker/role verification through the owner.
     * @param ?Closure(string,object,object):bool $policy Trusted retention/maintenance policy, no default entitlement.
     * @param ?Closure(string,object):void $checkpoint Fault observation seam; never an effect executor. */
    public function __construct(
        private Connection $connection,
        private Closure $verifyBinding,
        private ?ArchiveStore $archives = null,
        ?RecoveryAnchor $anchor = null,
        private ?Closure $policy = null,
        ?Closure $checkpoint = null,
        ?ClusterRouteResolver $clusters = null,
        private bool $forceDropOnDelete = false,
        ?ConnectionFactory $connectionFactory = null,
        ?int $connectTimeoutSeconds = null,
        ?int $lockTimeoutMs = null,
        ?int $statementTimeoutMs = null,
    ) {
        $this->operations = new LifecycleOperations($connection, $anchor, $checkpoint);
        $this->targets = new ClusterTargets($connection, $clusters, $connectionFactory, $connectTimeoutSeconds, $lockTimeoutMs, $statementTimeoutMs);
        $this->fences = new DualFence($connection, $this->targets);
        $this->archiveVerifier = new ArchiveVerifier($this->operations, $archives);
    }

    public function request(ExportIntent|DeleteIntent $intent, OperationKey $key, Admission $admission): OperationReceipt
    {
        $kind = $intent instanceof ExportIntent ? 'export' : 'delete';
        $admission->assertAllowed($kind, $intent->resourceRef);
        $this->configured();
        $receipt = $this->register($intent, $key, $admission, $kind);
        if ($receipt->status !== OperationStatus::Accepted) {
            return $this->query($this->operations->reference($receipt), $admission);
        }

        return $this->execute($receipt->operationId, $admission);
    }

    public function hasOperation(string $id): bool
    {
        return $this->operations->table()->where('id', $id)->exists();
    }

    public function query(OperationRef $ref, Admission $admission): OperationReceipt
    {
        $r = $this->referenced($ref, $admission, 'query');
        $kind = DbRow::str($r, 'kind');
        $this->assertOperationHistory($r);
        $status = DbRow::str($r, 'status');
        $this->operations->resource($r, allowDeleted: in_array($kind, ['delete', 'drop_unactivated'], true) && in_array($status, [OperationStatus::Succeeded->value, OperationStatus::Cancelled->value], true));
        if ($kind === 'export' && $status === OperationStatus::Succeeded->value) {
            $this->archiveVerifier->verifyRecorded($r);
        }

        return $this->operations->receipt($r);
    }

    /**
     * Archive-free saga compensation dropping an unactivated provisioning database under physical fencing.
     */
    public function dropUnactivated(
        string $resourceRef,
        string $incarnation,
        OperationKey $claimKey,
        Admission $admission,
        ?string $expectedDatabaseOid = null,
    ): OperationReceipt {
        return new UnactivatedDrop($this->connection, $this->operations, $this->targets)
            ->drop($resourceRef, $incarnation, $claimKey, $admission, $expectedDatabaseOid);
    }

    public function queryExport(ExportRef $ref, Admission $admission): ExportReceipt
    {
        $r = $this->referenced($ref->operation, $admission, 'query');
        $this->operations->history();
        if (DbRow::str($r, 'kind') !== 'export' || DbRow::optStr($r, 'export_id') !== $ref->exportId) {
            throw new OriginalOperationMissing('Original export reference mismatch.');
        }
        $state = ExportState::fromOperation(DbRow::operationStatus($r));
        $manifest = $state === ExportState::Ready ? $this->archiveVerifier->verifyRecorded($r) : null;

        return new ExportReceipt($ref, $state, $manifest);
    }

    public function cancel(OperationRef $ref, Admission $admission): OperationReceipt
    {
        $row = $this->referenced($ref, $admission, 'cancel');
        $rowId = DbRow::str($row, 'id');
        $this->assertOperationHistory($row);

        return $this->connection->transaction(function () use ($rowId): OperationReceipt {
            $r = $this->operations->table()->where('id', $rowId)->lockForUpdate()->first();
            if ($r === null) {
                throw new OriginalOperationMissing('Original operation not found');
            }
            $status = DbRow::str($r, 'status');
            if ($status === OperationStatus::Succeeded->value) {
                throw new ClaimUnavailable('Completed operation cannot be cancelled.');
            }
            if (DbRow::bool($r, 'cancel_requested')) {
                return $this->operations->receipt($r);
            }
            $this->operations->table()->where('id', $rowId)->update(['cancel_requested' => true, 'status' => $status === OperationStatus::Accepted->value ? OperationStatus::Cancelled->value : $status, 'receipt_version' => DbRow::int($r, 'receipt_version') + 1]);

            return $this->operations->receipt($this->operations->find($rowId));
        });
    }

    public function reconcile(OperationRef $ref, Admission $admission): OperationReceipt
    {
        $r = $this->referenced($ref, $admission, 'reconcile');
        $this->configured();
        $this->operations->history();

        return new PhysicalFence($this->connection)->run(DbRow::str($r, 'database_name'), function (Closure $fence) use ($ref, $admission): OperationReceipt {
            $r = $this->referenced($ref, $admission, 'reconcile');
            $this->guard($r, $fence, allowDeleted: true);
            $status = DbRow::str($r, 'status');
            if (in_array($status, [OperationStatus::Succeeded->value, OperationStatus::Cancelled->value], true)) {
                return $this->query($ref, $admission);
            }
            if (! in_array($status, [OperationStatus::Running->value, OperationStatus::Unknown->value], true)) {
                throw new ClaimUnavailable('Only an original submitted attempt can be reconciled.');
            }
            $kind = DbRow::str($r, 'kind');
            if ($kind === 'drop_unactivated') {
                throw new ClaimUnavailable('Retry dropUnactivated() for unactivated compensation.');
            }
            $clusterId = DbRow::str($r, 'cluster_id');
            // A backend may release its advisory lock while a delayed command is still running.
            if ($this->targets->backendActive($clusterId, DbRow::raw($r, 'backend_pid'), DbRow::optStr($r, 'backend_start'))) {
                throw new ResourceQuarantined('Original physical backend still exists; quarantine until excluded.');
            }
            if ($kind === 'export') {
                $archives = $this->archives ?? throw new ArchiveUnverified('Archive store required.');
                $manifest = $archives->recover(DbRow::str($r, 'export_id'));
                if ($manifest === null) {
                    return $this->unknown($r);
                }
                $this->archiveVerifier->assertMatches($r, $manifest);
                $fence();

                return $this->publish($r, $manifest, ObservedEffect::Archived->value);
            }
            // Absence is accepted only after the original attempt was submitted and old backend excluded.
            if ($this->targets->database(DbRow::str($r, 'database_name'), $clusterId) !== null) {
                return $this->unknown($r);
            }
            $this->archiveVerifier->verifyForDelete($r);
            $this->assertPolicy($r);
            $fence();

            return $this->publish($r, null, ObservedEffect::Dropped->value);
        });
    }

    public function verifiedArchiveFor(ExportRef $ref, Admission $admission): ArchiveManifest
    {
        $receipt = $this->queryExport($ref, $admission);

        return $receipt->manifest ?? throw new ArchiveUnverified('archive_unverified: original export is not ready');
    }

    public function assertHistory(): string
    {
        return $this->operations->history();
    }

    public function recoveryAnchor(): RecoveryAnchor
    {
        return $this->operations->recoveryAnchor();
    }

    private function register(ExportIntent|DeleteIntent $intent, OperationKey $key, Admission $admission, string $kind): OperationReceipt
    {
        return $this->connection->transaction(function () use ($intent, $key, $admission, $kind): OperationReceipt {
            OperationKeys::lock($this->connection, $key, true);
            $generation = $this->operations->history();
            $old = $this->operations->table()->where('key_hash', $key->storageKey())->lockForUpdate()->first();
            if ($old !== null) {
                if (DbRow::str($old, 'key_namespace') !== $key->namespace
                    || DbRow::str($old, 'operation_key') !== $key->key
                    || ! hash_equals(DbRow::str($old, 'input_digest'), $intent->digest())
                    || DbRow::str($old, 'kind') !== $kind) {
                    throw new ClaimConflict('Original operation intent differs, including after tombstone.');
                }
                $admission->assertAllowed($kind, DbRow::str($old, 'resource_ref'));

                return $this->operations->receipt($old);
            }
            $resource = $this->connection->table('tenant_pg_resources')->where('resource_ref', $intent->resourceRef)->lockForUpdate()->first();
            if ($resource === null || DbRow::raw($resource, 'deleted_at') !== null) {
                throw new ContextUnavailable;
            }
            $resourceIncarnation = DbRow::str($resource, 'incarnation');
            if ($resourceIncarnation !== $intent->incarnation) {
                throw new StaleIncarnation;
            }
            if (ResourceStatus::ofRow($resource)?->admitsLifecycle() !== true || DbRow::str($resource, 'recovery_generation') !== $generation) {
                throw new ResourceQuarantined;
            }
            ($this->verifyBinding)($resource);
            $resourceRef = DbRow::str($resource, 'resource_ref');
            if ($this->operations->table()->where('resource_ref', $resourceRef)->whereIn('status', [OperationStatus::Accepted->value, OperationStatus::Running->value, OperationStatus::Unknown->value])->exists()) {
                throw new ResourceQuarantined('Original target has an unresolved operation.');
            }
            if ($this->policy === null || ($this->policy)($kind, $intent, $resource) !== true) {
                throw new RetentionHistoryMissing('retention_history_missing: host policy refuses operation');
            }
            $r = [
                'id' => (string) Str::uuid7(),
                'key_hash' => $key->storageKey(),
                'key_namespace' => $key->namespace,
                'operation_key' => $key->key,
                'input_digest' => $intent->digest(),
                'kind' => $kind,
                'purpose_ref' => $intent instanceof DeleteIntent ? $intent->policyIntentRef : $intent->retentionProfileRef,
                'resource_ref' => $resourceRef,
                'incarnation' => $resourceIncarnation,
                'cluster_id' => DbRow::str($resource, 'cluster_id'),
                'database_name' => DbRow::str($resource, 'database_name'),
                'route_revision' => DbRow::str($resource, 'route_revision'),
                'recovery_generation' => $generation,
                'status' => OperationStatus::Accepted->value,
                'attempt_generation' => 0,
                'receipt_version' => 1,
                'observed_effect' => ObservedEffect::None->value,
                'cancel_requested' => false,
                'export_id' => $intent instanceof ExportIntent ? (string) Str::uuid7() : null,
                'export_ref' => $intent instanceof DeleteIntent && $intent->exportRef !== null
                    ? json_encode(['exportId' => $intent->exportRef->exportId, 'operation' => get_object_vars($intent->exportRef->operation)], JSON_THROW_ON_ERROR)
                    : null,
                'destination_ref' => $intent instanceof ExportIntent ? $intent->destinationRef : null,
                'retention_ref' => $intent instanceof ExportIntent ? $intent->retentionProfileRef : null,
                'manifest' => null,
                'backend_pid' => null,
                'backend_start' => null,
                'database_oid' => null,
            ];
            $r['intent_digest'] = CanonicalIntent::digest(['inputDigest' => $r['input_digest'], 'clusterBinding' => $r['cluster_id'], 'database' => $r['database_name'], 'routeRevision' => $r['route_revision'], 'recoveryGeneration' => $generation]);
            if ($kind === 'delete') {
                $this->archiveVerifier->verifyForDelete((object) $r);
            }
            // Anchor is write-ahead: an interrupted registration leaves an orphan that fails closed.
            AnchorHistory::remember(
                $this->connection,
                $this->operations->recoveryAnchor(),
                'tenant_pg_lifecycle_operations',
                $r,
            );
            $this->operations->table()->insert($r);

            return $this->operations->receipt((object) $r);
        });
    }

    private function execute(string $id, Admission $admission): OperationReceipt
    {
        $row = $this->operations->find($id);
        $clusterId = DbRow::str($row, 'cluster_id');
        $databaseName = DbRow::str($row, 'database_name');
        $operation = $row;

        return $this->fences->run(
            $clusterId,
            $databaseName,
            function (Connection $target, Closure $fence) use ($id, &$operation, $admission): OperationReceipt {
                return $this->runFencedOperation($id, $operation, $target, $fence, $admission);
            },
            beforeTarget: function (Closure $catalogFence) use ($id, &$operation, $admission): ?OperationReceipt {
                $operation = $this->operations->find($id);
                $this->guard($operation, $catalogFence);
                $kind = DbRow::str($operation, 'kind');
                $admission->assertAllowed($kind, DbRow::str($operation, 'resource_ref'));
                if (DbRow::str($operation, 'status') !== OperationStatus::Accepted->value) {
                    return $this->operations->receipt($operation);
                }
                ($this->verifyBinding)($this->operations->resource($operation));
                if ($kind === 'delete') {
                    $this->archiveVerifier->verifyForDelete($operation);
                }

                return null;
            },
        );
    }

    /** @param Closure(): void $fence */
    private function runFencedOperation(string $id, object $r, Connection $target, Closure $fence, Admission $admission): OperationReceipt
    {
        $rKind = DbRow::str($r, 'kind');
        $rResourceRef = DbRow::str($r, 'resource_ref');
        $rIncarnation = DbRow::str($r, 'incarnation');
        $rDatabaseName = DbRow::str($r, 'database_name');
        $database = $this->targets->databaseOn($target, $rDatabaseName) ?? throw new ClaimUnavailable('Physical target missing before submission.');
        $databaseOidRaw = DbRow::raw($database, 'oid');
        $databaseOid = (is_int($databaseOidRaw) || is_string($databaseOidRaw)) ? (string) $databaseOidRaw : throw new ClaimUnavailable('Database OID missing.');
        $backend = $target->selectOne('SELECT pid,backend_start::text AS started FROM pg_stat_activity WHERE pid=pg_backend_pid()');
        if (! is_object($backend)) {
            throw new ClaimUnavailable('Backend identity unavailable.');
        }
        $rId = DbRow::str($r, 'id');
        $this->connection->transaction(function () use ($rId, $rResourceRef, $rIncarnation, $rKind, $databaseOid, $backend): void {
            if ($this->operations->table()->where('id', $rId)->where('status', OperationStatus::Accepted->value)->where('cancel_requested', false)->update(['status' => OperationStatus::Running->value, 'attempt_generation' => 1, 'receipt_version' => 2, 'database_oid' => $databaseOid, 'backend_pid' => DbRow::raw($backend, 'pid'), 'backend_start' => DbRow::str($backend, 'started')]) !== 1) {
                throw new ClaimUnavailable('Attempt changed before submission.');
            }
            $updated = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $rResourceRef)
                ->where('incarnation', $rIncarnation)
                ->whereNull('deleted_at')
                ->update(['status' => $rKind === 'export' ? ResourceStatus::Exporting->value : ResourceStatus::Deleting->value]);
            if ($updated !== 1) {
                throw new ClaimUnavailable('Resource changed before submission.');
            }
        });
        $r = $this->operations->find($id);
        try {
            $this->operations->checkpoint('before-effect', $r);
            $this->guard($r, $fence);
            $admission->assertAllowed($rKind, $rResourceRef);
            $this->assertPolicy($r);
            if (DbRow::bool($this->operations->find($id), 'cancel_requested')) {
                return $this->publish($r, null, ObservedEffect::None->value);
            }
            if ($rKind === 'export') {
                $archives = $this->archives ?? throw new ArchiveUnverified('Archive store required.');
                $manifest = $archives->write($this->operations->resource($r), $id, DbRow::str($r, 'export_id'), DbRow::str($r, 'destination_ref'));
                $this->operations->checkpoint('after-export', $r);
                $this->guard($r, $fence);
                $this->archiveVerifier->assertMatches($r, $manifest);

                return $this->publish($r, $manifest, ObservedEffect::Archived->value);
            }
            $this->archiveVerifier->verifyForDelete($r);
            ($this->verifyBinding)($this->operations->resource($r));
            $this->guard($r, $fence);
            $expectedOid = DbRow::optStr($r, 'database_oid');
            if ($expectedOid === null || $expectedOid === '') {
                throw new ClaimUnavailable('Original database OID missing before DROP.');
            }
            $this->targets->assertSafeToDrop($target, $rDatabaseName, $expectedOid);
            // Direct pinned PDO: Illuminate must never reconnect/retry a lost DDL reply.
            $pdo = $target->getPdo();
            $fence();
            $dropSql = 'DROP DATABASE '.PostgresIdentifier::quote($rDatabaseName);
            if ($this->forceDropOnDelete) {
                $dropSql .= ' WITH (FORCE)';
            }
            $pdo->exec($dropSql);
            $this->operations->checkpoint('after-drop', $r);
            $this->guard($r, $fence);
            if ($this->targets->databaseOn($target, $rDatabaseName) !== null) {
                throw new ClaimUnavailable('DROP has not been observed.');
            }

            return $this->publish($r, null, ObservedEffect::Dropped->value);
        } catch (Throwable $e) {
            try {
                $this->unknown($this->operations->find($id));
            } catch (Throwable) {
            }
            throw $e;
        }
    }

    private function publish(object $r, ?ArchiveManifest $manifest, string $effect): OperationReceipt
    {
        $this->operations->history();
        $id = DbRow::str($r, 'id');
        $expectedAttemptGeneration = DbRow::int($r, 'attempt_generation');
        $resourceRef = DbRow::str($r, 'resource_ref');
        $incarnation = DbRow::str($r, 'incarnation');

        return $this->connection->transaction(function () use ($r, $id, $expectedAttemptGeneration, $resourceRef, $incarnation, $manifest, $effect): OperationReceipt {
            $current = $this->operations->table()->where('id', $id)->lockForUpdate()->first();
            $resource = $this->operations->resource($r);
            if ($current === null || ! DbRow::operationStatus($current)->isInFlight() || DbRow::int($current, 'attempt_generation') !== $expectedAttemptGeneration) {
                throw new ClaimUnavailable('Attempt changed before publication.');
            }
            $cancel = DbRow::bool($current, 'cancel_requested');
            $status = $cancel ? OperationStatus::Cancelled->value : OperationStatus::Succeeded->value;
            $receiptVersion = DbRow::int($current, 'receipt_version') + 1;
            $changes = ['status' => $status, 'observed_effect' => $effect, 'receipt_version' => $receiptVersion];
            if ($manifest !== null) {
                $changes['manifest'] = json_encode(get_object_vars($manifest), JSON_THROW_ON_ERROR);
            }
            $this->operations->table()->where('id', $id)->update($changes);
            $target = ['status' => $effect === ObservedEffect::Dropped->value ? ResourceStatus::Deleted->value : ($cancel ? ResourceStatus::Quarantined->value : ResourceStatus::Exported->value)];
            $resourceQuery = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)
                ->where('incarnation', $incarnation)
                ->whereNull('deleted_at');
            if ($effect === ObservedEffect::Dropped->value) {
                $target['deleted_at'] = new DateTimeImmutable;
                $target['capacity_released'] = true;
                $resourceQuery->where('capacity_released', false);
            }
            $updated = $resourceQuery->update($target);
            if ($updated !== 1) {
                throw new ClaimUnavailable('Resource changed before publication.');
            }
            // An observed DROP removed the database, including when the receipt is cancelled.
            if ($effect === ObservedEffect::Dropped->value) {
                $this->operations->releaseDatabaseCapacity($resource);
            }
            $this->connection->table('tenant_pg_lifecycle_outbox')->insert(['operation_id' => $id, 'resource_ref' => $resourceRef, 'incarnation' => $incarnation, 'effect' => $effect, 'receipt_version' => $receiptVersion]);

            return $this->operations->receipt($this->operations->find($id));
        });
    }

    private function unknown(object $r): OperationReceipt
    {
        $id = DbRow::str($r, 'id');
        $resourceRef = DbRow::str($r, 'resource_ref');
        $incarnation = DbRow::str($r, 'incarnation');
        $this->connection->transaction(function () use ($id, $resourceRef, $incarnation): void {
            $current = $this->operations->table()->where('id', $id)->lockForUpdate()->first();
            if ($current !== null && DbRow::operationStatus($current)->isInFlight()) {
                $this->operations->table()->where('id', $id)->update(['status' => OperationStatus::Unknown->value, 'observed_effect' => ObservedEffect::Quarantined->value, 'receipt_version' => DbRow::int($current, 'receipt_version') + 1]);
                $this->connection->table('tenant_pg_resources')->where('resource_ref', $resourceRef)->where('incarnation', $incarnation)->update(['status' => ResourceStatus::Quarantined->value]);
            }
        });

        return $this->operations->receipt($this->operations->find($id));
    }

    /** @param Closure(): void $fence */
    private function guard(object $r, Closure $fence, bool $allowDeleted = false): void
    {
        $fence();
        $generation = $this->operations->history();
        if ($generation !== DbRow::str($r, 'recovery_generation')) {
            throw new ResourceQuarantined('Stale recovery generation.');
        }
        $this->operations->resource($r, $allowDeleted);
        $fence();
    }

    private function referenced(OperationRef $ref, Admission $admission, string $purpose): object
    {
        $admission->assertAllowed($purpose, $ref->resourceRef);
        $r = $this->operations->find($ref->operationId);
        if (DbRow::str($r, 'key_namespace') !== $ref->namespace || DbRow::str($r, 'resource_ref') !== $ref->resourceRef || DbRow::str($r, 'incarnation') !== $ref->incarnation) {
            throw new OriginalOperationMissing('Original operation reference differs.');
        }

        return $r;
    }

    private function assertPolicy(object $r): void
    {
        $kind = DbRow::str($r, 'kind');
        if ($kind === 'export') {
            $intent = new ExportIntent(DbRow::str($r, 'resource_ref'), DbRow::str($r, 'incarnation'), DbRow::str($r, 'destination_ref'), DbRow::str($r, 'retention_ref'));
        } else {
            $exportRefJson = DbRow::optStr($r, 'export_ref');
            $ref = $exportRefJson === null ? null : CatalogPayloadDecoder::exportRef($exportRefJson);
            $intent = new DeleteIntent(DbRow::str($r, 'resource_ref'), DbRow::str($r, 'incarnation'), $ref, DbRow::str($r, 'purpose_ref'));
        }
        if ($this->policy === null || ($this->policy)($kind, $intent, $this->operations->resource($r, allowDeleted: true)) !== true) {
            throw new RetentionHistoryMissing('retention_history_missing: host policy refuses operation');
        }
    }

    private function configured(): void
    {
        if ($this->archives === null || $this->policy === null) {
            throw new ArchiveUnverified('Qualified archive writer/verifier and explicit retention policy required.');
        }
        $this->operations->history();
    }

    private function assertOperationHistory(object $row): void
    {
        if ($this->operations->hasAnchor() || DbRow::str($row, 'kind') !== 'drop_unactivated') {
            $this->operations->history();
        }
    }
}
