<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\OperationReceipt;

/**
 * Records (or resumes) a drop_unactivated operation and moves its unactivated resource to `deleting`
 * inside one catalog transaction after locking and verifying all owning catalog rows.
 *
 * @internal
 */
#[Internal]
final readonly class UnactivatedDropClaimer
{
    public function __construct(
        private Connection $connection,
        private LifecycleOperations $operations,
    ) {}

    /**
     * @return array{opId: string, done: ?OperationReceipt, generation: string}
     */
    public function claim(DropRequest $request, ?string $generation, ?object $liveDb, ?string $liveOid): array
    {
        return $this->connection->transaction(fn (): array => $this->claimInTransaction($request, $generation, $liveDb, $liveOid));
    }

    public static function closeProvisionAttempt(Connection $connection, object $provision): void
    {
        $connection->table('tenant_pg_provision_attempts')
            ->where('id', DbRow::str($provision, 'id'))
            ->whereIn('status', [OperationStatus::Accepted->value, OperationStatus::Running->value, OperationStatus::Unknown->value])
            ->update([
                'status' => OperationStatus::Cancelled->value,
                'cancel_requested' => true,
                'observed_effect' => ObservedEffect::Quarantined->value,
                'receipt_version' => DbRow::int($provision, 'receipt_version') + 1,
            ]);
    }

    /**
     * @return array{opId: string, done: ?OperationReceipt, generation: string}
     */
    private function claimInTransaction(DropRequest $request, ?string $generation, ?object $liveDb, ?string $liveOid): array
    {
        $resource = $this->connection->table('tenant_pg_resources')
            ->where('resource_ref', $request->resourceRef)
            ->lockForUpdate()
            ->first();
        if ($resource === null) {
            throw new ContextUnavailable;
        }
        if (DbRow::str($resource, 'incarnation') !== $request->incarnation) {
            throw new StaleIncarnation;
        }
        if (DbRow::str($resource, 'database_name') !== $request->databaseName || DbRow::str($resource, 'cluster_id') !== $request->clusterId) {
            throw new ResourceQuarantined('Target binding changed before unactivated drop.');
        }

        $existingOp = $this->operations->table()->where('key_hash', $request->keyHash)->lockForUpdate()->first();
        if (DbRow::raw($resource, 'deleted_at') !== null || DbRow::str($resource, 'status') === ResourceStatus::Deleted->value) {
            if ($liveDb !== null) {
                throw new ClaimUnavailable('Refusing compensation retry against a reused database name.');
            }
            if ($existingOp !== null && DbRow::operationStatus($existingOp)->isSettled()) {
                $recordedOid = DbRow::optStr($existingOp, 'database_oid');
                if ($request->expectedOid !== null && $recordedOid !== null && $recordedOid !== $request->expectedOid) {
                    throw new ClaimUnavailable('Original database OID differs on compensation retry.');
                }

                return [
                    'opId' => DbRow::str($existingOp, 'id'),
                    'done' => $this->operations->receipt($existingOp),
                    'generation' => DbRow::str($resource, 'recovery_generation'),
                ];
            }

            throw new ContextUnavailable;
        }

        if ($existingOp !== null && DbRow::str($existingOp, 'status') === OperationStatus::Cancelled->value && DbRow::str($existingOp, 'observed_effect') === ObservedEffect::None->value) {
            return [
                'opId' => DbRow::str($existingOp, 'id'),
                'done' => $this->operations->receipt($existingOp),
                'generation' => DbRow::str($resource, 'recovery_generation'),
            ];
        }

        $provision = $this->connection->table('tenant_pg_provision_attempts')
            ->where('key_hash', $request->claimKey->storageKey())
            ->lockForUpdate()
            ->first();
        if ($provision === null
            || DbRow::str($provision, 'key_namespace') !== $request->claimKey->namespace
            || DbRow::str($provision, 'operation_key') !== $request->claimKey->key
            || DbRow::str($provision, 'resource_ref') !== $request->resourceRef
            || DbRow::str($provision, 'incarnation') !== $request->incarnation
            || DbRow::str($provision, 'database_name') !== $request->databaseName
            || DbRow::str($provision, 'cluster_id') !== $request->clusterId) {
            throw new ClaimConflict('Original provisioning claim mismatch.');
        }

        $signupKey = DbRow::optStr($resource, 'signup_key');
        if ($signupKey !== null && ! hash_equals($signupKey, $request->claimKey->storageKey())) {
            throw new ClaimConflict('Resource provisioning signup key differs.');
        }

        $resourceGeneration = DbRow::str($resource, 'recovery_generation');
        if ($generation !== null && $resourceGeneration !== $generation) {
            throw new ResourceQuarantined('Stale recovery generation.');
        }

        $resourceId = DbRow::str($resource, 'id');
        $activatedOperationExists = $this->connection->table('tenant_pg_operations')
            ->where('resource_id', $resourceId)
            ->orWhere(static function (Builder $query) use ($request): void {
                $query->where('resource_ref', $request->resourceRef)->where('incarnation', $request->incarnation);
            })
            ->exists();
        if ($activatedOperationExists) {
            throw new ResourceQuarantined('Activated claim operation exists; cannot drop unactivated.');
        }

        $status = DbRow::str($resource, 'status');
        $resumable = $status === ResourceStatus::Deleting->value
            && $existingOp !== null
            && DbRow::operationStatus($existingOp)->isInFlight();
        if ($status !== ResourceStatus::Provisioning->value && ! $resumable) {
            throw new ResourceQuarantined('Activated or non-provisioning database cannot be dropped via unactivated compensation.');
        }

        if ($liveOid !== null && $request->expectedOid === null) {
            throw new ClaimUnavailable('Supply the independently retained original database OID before compensation.');
        }

        $recordedOid = $existingOp === null ? null : DbRow::optStr($existingOp, 'database_oid');
        if ($request->expectedOid !== null && $recordedOid !== null && $request->expectedOid !== $recordedOid) {
            throw new ClaimUnavailable('Original database OID differs on compensation retry.');
        }
        if ($liveOid === null && $request->expectedOid !== null && $recordedOid === null) {
            throw new ClaimUnavailable('Expected physical database missing.');
        }

        if ($existingOp !== null) {
            $opId = DbRow::str($existingOp, 'id');
            $this->operations->table()->where('id', $opId)->update([
                'status' => OperationStatus::Running->value,
                'attempt_generation' => DbRow::int($existingOp, 'attempt_generation') + 1,
                'receipt_version' => DbRow::int($existingOp, 'receipt_version') + 1,
                'database_oid' => $request->expectedOid ?? $recordedOid,
            ]);
        } else {
            $opId = $this->insertOperation($request, $resource, $generation, $resourceGeneration);
        }

        if (DbRow::str($provision, 'status') === OperationStatus::Accepted->value) {
            self::closeProvisionAttempt($this->connection, $provision);
        }

        $updated = $this->connection->table('tenant_pg_resources')
            ->where('id', $resourceId)
            ->whereIn('status', [ResourceStatus::Provisioning->value, ResourceStatus::Deleting->value])
            ->where('incarnation', $request->incarnation)
            ->whereNull('deleted_at')
            ->update(['status' => ResourceStatus::Deleting->value]);
        if ($updated !== 1) {
            throw new ResourceQuarantined('Concurrent activation or resource state change excluded unactivated drop.');
        }

        return ['opId' => $opId, 'done' => null, 'generation' => $resourceGeneration];
    }

    /** Inserts the first drop_unactivated row; with an external anchor the key is remembered there first. */
    private function insertOperation(DropRequest $request, object $resource, ?string $generation, string $resourceGeneration): string
    {
        $opId = (string) Str::uuid7();
        $effectiveGeneration = $generation ?? $resourceGeneration;
        $inputDigest = CanonicalIntent::digest([
            'schemaVersion' => 1,
            'operationKind' => 'drop_unactivated',
            'resourceRef' => $request->resourceRef,
            'incarnation' => $request->incarnation,
            'claimKeyHash' => $request->claimKey->storageKey(),
        ]);
        $row = [
            'id' => $opId,
            'key_hash' => $request->keyHash,
            'key_namespace' => $request->claimKey->namespace,
            'operation_key' => $request->claimKey->key,
            'input_digest' => $inputDigest,
            'intent_digest' => CanonicalIntent::digest([
                'inputDigest' => $inputDigest,
                'clusterBinding' => $request->clusterId,
                'database' => $request->databaseName,
                'routeRevision' => DbRow::str($resource, 'route_revision'),
                'recoveryGeneration' => $effectiveGeneration,
            ]),
            'kind' => 'drop_unactivated',
            'purpose_ref' => 'saga:drop_unactivated',
            'resource_ref' => $request->resourceRef,
            'incarnation' => $request->incarnation,
            'cluster_id' => $request->clusterId,
            'database_name' => $request->databaseName,
            'route_revision' => DbRow::str($resource, 'route_revision'),
            'recovery_generation' => $effectiveGeneration,
            'status' => OperationStatus::Running->value,
            'attempt_generation' => 1,
            'receipt_version' => 1,
            'observed_effect' => ObservedEffect::None->value,
            'cancel_requested' => false,
            'export_id' => null,
            'export_ref' => null,
            'destination_ref' => null,
            'retention_ref' => null,
            'manifest' => null,
            'backend_pid' => null,
            'backend_start' => null,
            'database_oid' => $request->expectedOid,
        ];

        if ($this->operations->hasAnchor()) {
            AnchorHistory::remember(
                $this->connection,
                $this->operations->recoveryAnchor(),
                'tenant_pg_lifecycle_operations',
                $row,
            );
        }

        $this->operations->table()->insert($row);

        return $opId;
    }
}
