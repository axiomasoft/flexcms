<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Postgres\Admission;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;

/**
 * Saga compensation coordinator for a provisioning claim that never activated: validates input and
 * fast-path replay states, acquires catalog and target fences via DualFence, then delegates row
 * claiming to UnactivatedDropClaimer and fenced DROP execution to UnactivatedDropExecutor.
 */
#[Internal]
final readonly class UnactivatedDrop
{
    private DualFence $fences;

    private UnactivatedDropClaimer $claimer;

    private UnactivatedDropExecutor $executor;

    public function __construct(
        private Connection $connection,
        private LifecycleOperations $operations,
        private ClusterTargets $targets,
    ) {
        $this->fences = new DualFence($connection, $targets);
        $this->claimer = new UnactivatedDropClaimer($connection, $operations);
        $this->executor = new UnactivatedDropExecutor($connection, $operations, $targets);
    }

    /**
     * Archive-free saga compensation dropping an unactivated provisioning database under physical fencing.
     */
    public function drop(
        string $resourceRef,
        string $incarnation,
        OperationKey $claimKey,
        Admission $admission,
        ?string $expectedDatabaseOid = null,
    ): OperationReceipt {
        CanonicalIntent::reference($resourceRef);
        CanonicalIntent::reference($incarnation);
        if ($expectedDatabaseOid !== null && preg_match('/\A[0-9]{1,20}\z/D', $expectedDatabaseOid) !== 1) {
            throw new ClaimUnavailable('Invalid expected database OID.');
        }
        $admission->assertAllowed('drop_unactivated', $resourceRef);

        if ($this->operations->hasAnchor()) {
            $this->operations->history();
        }

        $initialResource = $this->connection->table('tenant_pg_resources')->where('resource_ref', $resourceRef)->first();
        if ($initialResource === null) {
            throw new ContextUnavailable;
        }
        if (DbRow::str($initialResource, 'incarnation') !== $incarnation) {
            throw new StaleIncarnation;
        }

        $databaseName = DbRow::str($initialResource, 'database_name');
        $clusterId = DbRow::str($initialResource, 'cluster_id');
        PostgresIdentifier::assert($databaseName);

        $compKeyHash = hash('sha256', "tenant:drop_unactivated:v1\0".$claimKey->storageKey()."\0".$resourceRef."\0".$incarnation);
        $existingOp = $this->operations->table()->where('key_hash', $compKeyHash)->first();

        if ($existingOp !== null && DbRow::str($existingOp, 'status') === OperationStatus::Cancelled->value && DbRow::str($existingOp, 'observed_effect') === ObservedEffect::None->value) {
            $this->operations->resource($existingOp);

            return $this->operations->receipt($existingOp);
        }

        if (DbRow::raw($initialResource, 'deleted_at') !== null || DbRow::str($initialResource, 'status') === ResourceStatus::Deleted->value) {
            if ($this->targets->database($databaseName, $clusterId) !== null) {
                throw new ClaimUnavailable('Refusing compensation retry against a reused database name.');
            }
            if ($existingOp !== null && DbRow::operationStatus($existingOp)->isSettled()) {
                $recordedOid = DbRow::optStr($existingOp, 'database_oid');
                if ($expectedDatabaseOid !== null && $recordedOid !== null && $recordedOid !== $expectedDatabaseOid) {
                    throw new ClaimUnavailable('Original database OID differs on compensation retry.');
                }

                return $this->operations->receipt($existingOp);
            }

            throw new ContextUnavailable;
        }

        $initialStatus = DbRow::str($initialResource, 'status');
        $initialGeneration = DbRow::str($initialResource, 'recovery_generation');
        $resumableDelete = $initialStatus === ResourceStatus::Deleting->value
            && $existingOp !== null
            && DbRow::operationStatus($existingOp)->isInFlight();
        if ($initialStatus !== ResourceStatus::Provisioning->value && ! $resumableDelete) {
            throw new ResourceQuarantined('Activated or non-provisioning database cannot be dropped via unactivated compensation.');
        }

        $request = new DropRequest($resourceRef, $incarnation, $claimKey, $databaseName, $clusterId, $expectedDatabaseOid, $compKeyHash, $initialGeneration);
        $generation = null;

        return $this->fences->run(
            $request->clusterId,
            $request->databaseName,
            function (Connection $target, Closure $assertBothFences) use ($request, &$generation): OperationReceipt {
                return $this->runUnderFences($request, $target, $generation, $assertBothFences);
            },
            beforeTarget: function () use ($request, &$generation): ?OperationReceipt {
                $generation = $this->operations->hasAnchor() ? $this->operations->history() : null;
                if ($generation !== null && $request->initialGeneration !== $generation) {
                    throw new ResourceQuarantined('Stale recovery generation.');
                }

                return null;
            },
        );
    }

    /** @param Closure(): void $assertBothFences */
    private function runUnderFences(DropRequest $request, Connection $target, ?string $generation, Closure $assertBothFences): OperationReceipt
    {
        $liveDb = $this->targets->databaseOn($target, $request->databaseName);
        $liveOid = null;
        if ($liveDb !== null) {
            $liveOidRaw = DbRow::raw($liveDb, 'oid');
            $liveOid = (is_int($liveOidRaw) || is_string($liveOidRaw))
                ? (string) $liveOidRaw
                : throw new ClaimUnavailable('Database OID missing.');
            if ($request->expectedOid !== null && $liveOid !== $request->expectedOid) {
                throw new ClaimUnavailable('Physical database OID does not match original unactivated database.');
            }
            if ($request->expectedOid !== null) {
                $this->targets->assertSafeToDrop($target, $request->databaseName, $request->expectedOid);
                $this->targets->verifyMarker($request->clusterId, $request->databaseName, $request->resourceRef, $request->incarnation, $generation ?? $request->initialGeneration);
            }
        }

        $claimed = $this->claimer->claim($request, $generation, $liveDb, $liveOid);
        if ($claimed['done'] !== null) {
            return $claimed['done'];
        }

        return $this->executor->execute($request, $target, $claimed['opId'], $claimed['generation'], $liveOid, $assertBothFences);
    }
}
