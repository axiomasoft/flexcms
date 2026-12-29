<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Throwable;

/**
 * Executes the fenced DROP DATABASE submission and publishes the final receipt, capacity release,
 * and outbox entry for an already-claimed drop_unactivated operation.
 *
 * @internal
 */
#[Internal]
final readonly class UnactivatedDropExecutor
{
    public function __construct(
        private Connection $connection,
        private LifecycleOperations $operations,
        private ClusterTargets $targets,
    ) {}

    /**
     * Re-validates the claimed resource, reserves the submission against cancellation, sends DROP DATABASE
     * and publishes the receipt. Any failure after the claim leaves the operation `unknown` for a retry.
     *
     * @param  Closure(): void  $assertBothFences
     */
    public function execute(
        DropRequest $request,
        Connection $target,
        string $opId,
        string $claimedGeneration,
        ?string $liveOid,
        Closure $assertBothFences,
    ): OperationReceipt {
        $opRow = $this->operations->find($opId);

        try {
            $this->operations->checkpoint('before-drop-unactivated', $opRow);
            $assertBothFences();
            if ($this->operations->hasAnchor()) {
                $this->operations->history();
            }

            $currentResource = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $request->resourceRef)
                ->first();
            if ($currentResource === null
                || DbRow::raw($currentResource, 'deleted_at') !== null
                || DbRow::str($currentResource, 'incarnation') !== $request->incarnation
                || DbRow::str($currentResource, 'status') !== ResourceStatus::Deleting->value) {
                throw new ResourceQuarantined('Unactivated target state changed before DROP.');
            }

            $activatedCheck = $this->connection->table('tenant_pg_operations')
                ->where('resource_id', DbRow::str($currentResource, 'id'))
                ->orWhere(static function (Builder $query) use ($request): void {
                    $query->where('resource_ref', $request->resourceRef)->where('incarnation', $request->incarnation);
                })
                ->exists();
            if ($activatedCheck) {
                throw new ResourceQuarantined('Activated claim operation exists; cannot drop unactivated.');
            }

            if ($liveOid !== null) {
                if (DbRow::bool($this->operations->find($opId), 'cancel_requested')) {
                    return $this->publish($opId, $request->resourceRef, $request->incarnation, $request->claimKey, dropped: false);
                }

                $originalOid = $request->expectedOid ?? throw new ClaimUnavailable('Original database OID is required for DROP.');
                $this->assertStillDroppable($target, $request->databaseName, $originalOid, $request->resourceRef, $request->incarnation);
                $this->targets->verifyMarker($request->clusterId, $request->databaseName, $request->resourceRef, $request->incarnation, $claimedGeneration);

                $backend = $target->selectOne('SELECT pid, backend_start::text AS started FROM pg_stat_activity WHERE pid = pg_backend_pid()');
                if (! is_object($backend)) {
                    throw new ClaimUnavailable('Backend identity unavailable.');
                }
                $now = $this->targets->databaseOn($target, $request->databaseName);
                $nowOid = $now === null ? null : DbRow::raw($now, 'oid');
                if ($now === null
                    || (! is_int($nowOid) && ! is_string($nowOid))
                    || (string) $nowOid !== $originalOid) {
                    throw new ClaimUnavailable('Original database changed before DROP.');
                }

                $targetPdo = $target->getPdo();
                $assertBothFences();
                // Reserve submission against cancelIntent before sending nontransactional DDL.
                $submitted = $this->operations->table()
                    ->where('id', $opId)
                    ->where('status', OperationStatus::Running->value)
                    ->where('cancel_requested', false)
                    ->update([
                        'backend_pid' => DbRow::raw($backend, 'pid'),
                        'backend_start' => DbRow::str($backend, 'started'),
                    ]);
                if ($submitted !== 1) {
                    if (! DbRow::bool($this->operations->find($opId), 'cancel_requested')) {
                        throw new ClaimUnavailable('Unactivated drop attempt changed before submission.');
                    }

                    return $this->publish($opId, $request->resourceRef, $request->incarnation, $request->claimKey, dropped: false);
                }
                $targetPdo->exec('DROP DATABASE '.PostgresIdentifier::quote($request->databaseName).' WITH (FORCE)');
                $this->operations->checkpoint('after-drop-unactivated', $opRow);
                $assertBothFences();
            }
            if ($this->targets->databaseOn($target, $request->databaseName) !== null) {
                throw new ClaimUnavailable('Database absence has not been observed.');
            }

            return $this->publish($opId, $request->resourceRef, $request->incarnation, $request->claimKey, dropped: true);
        } catch (Throwable $failure) {
            try {
                $this->markUnknown($opId);
            } catch (Throwable) {
            }
            throw $failure;
        }
    }

    private function publish(string $opId, string $resourceRef, string $incarnation, OperationKey $claimKey, bool $dropped): OperationReceipt
    {
        if ($this->operations->hasAnchor()) {
            $this->operations->history();
        }

        return $this->connection->transaction(function () use ($opId, $resourceRef, $incarnation, $claimKey, $dropped): OperationReceipt {
            $current = $this->operations->table()->where('id', $opId)->lockForUpdate()->first();
            if ($current === null
                || DbRow::str($current, 'kind') !== 'drop_unactivated'
                || ! DbRow::operationStatus($current)->isInFlight()) {
                throw new ClaimUnavailable('Unactivated drop attempt changed before publication.');
            }

            $resource = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)
                ->lockForUpdate()
                ->first();
            if ($resource === null
                || DbRow::raw($resource, 'deleted_at') !== null
                || DbRow::str($resource, 'incarnation') !== $incarnation
                || DbRow::str($resource, 'status') !== ResourceStatus::Deleting->value) {
                throw new ClaimUnavailable('Unactivated resource changed before publication.');
            }

            $provision = $this->connection->table('tenant_pg_provision_attempts')
                ->where('key_hash', $claimKey->storageKey())
                ->lockForUpdate()
                ->first();
            if ($provision === null
                || DbRow::str($provision, 'resource_ref') !== $resourceRef
                || DbRow::str($provision, 'incarnation') !== $incarnation
                || DbRow::str($provision, 'cluster_id') !== DbRow::str($resource, 'cluster_id')
                || DbRow::str($provision, 'database_name') !== DbRow::str($resource, 'database_name')) {
                throw new ClaimConflict('Original provisioning claim mismatch before publication.');
            }
            if (in_array(DbRow::str($provision, 'status'), [OperationStatus::Accepted->value, OperationStatus::Running->value, OperationStatus::Unknown->value], true)) {
                UnactivatedDropClaimer::closeProvisionAttempt($this->connection, $provision);
            }

            $receiptVersion = DbRow::int($current, 'receipt_version') + 1;
            $effect = $dropped ? ObservedEffect::Dropped->value : ObservedEffect::None->value;
            $this->operations->table()->where('id', $opId)->update([
                'status' => DbRow::bool($current, 'cancel_requested') ? OperationStatus::Cancelled->value : OperationStatus::Succeeded->value,
                'observed_effect' => $effect,
                'receipt_version' => $receiptVersion,
            ]);

            $updated = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)
                ->where('incarnation', $incarnation)
                ->where('status', ResourceStatus::Deleting->value)
                ->where('capacity_released', false)
                ->whereNull('deleted_at')
                ->update($dropped ? [
                    'status' => ResourceStatus::Deleted->value,
                    'deleted_at' => new DateTimeImmutable,
                    'capacity_released' => true,
                ] : ['status' => ResourceStatus::Quarantined->value]);
            if ($updated !== 1) {
                throw new ClaimUnavailable('Resource changed before publication.');
            }

            if ($dropped) {
                $this->operations->releaseDatabaseCapacity($resource);
            }

            $this->connection->table('tenant_pg_lifecycle_outbox')->insert([
                'operation_id' => $opId,
                'resource_ref' => $resourceRef,
                'incarnation' => $incarnation,
                'effect' => $effect,
                'receipt_version' => $receiptVersion,
            ]);

            return $this->operations->receipt($this->operations->find($opId));
        });
    }

    private function markUnknown(string $opId): void
    {
        $this->connection->transaction(function () use ($opId): void {
            $current = $this->operations->table()->where('id', $opId)->lockForUpdate()->first();
            if ($current !== null && DbRow::operationStatus($current)->isInFlight()) {
                $this->operations->table()->where('id', $opId)->update([
                    'status' => OperationStatus::Unknown->value,
                    'observed_effect' => ObservedEffect::Quarantined->value,
                    'receipt_version' => DbRow::int($current, 'receipt_version') + 1,
                ]);
            }
        });
    }

    private function assertStillDroppable(
        Connection $target,
        string $databaseName,
        string $liveOid,
        string $resourceRef,
        string $incarnation,
    ): void {
        $this->targets->assertSafeToDrop($target, $databaseName, $liveOid);

        $resource = $this->connection->table('tenant_pg_resources')->where('resource_ref', $resourceRef)->first();
        if ($resource === null
            || DbRow::raw($resource, 'deleted_at') !== null
            || DbRow::str($resource, 'incarnation') !== $incarnation
            || DbRow::str($resource, 'status') !== ResourceStatus::Deleting->value) {
            throw new ResourceQuarantined('Target resource is no longer eligible for unactivated drop.');
        }
    }
}
