<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Exceptions\Context\UnsupportedProfile;
use Tenant\Postgres\Exceptions\OriginalOperationMissing;
use Tenant\Postgres\Exceptions\RecoveryUnsupported;
use Tenant\Postgres\Internal\Claim\ClaimReceiptStore;
use Tenant\Postgres\Internal\Claim\ClaimWithPool;
use Tenant\Postgres\Internal\Claim\ProvisionJournal;
use Tenant\Postgres\Internal\Lifecycle\ErrorBoundary;
use Tenant\Postgres\Internal\Lifecycle\LifecycleJournal;

/** One optional physical owner; public errors obey the frozen typed reason contract. */
#[Api(since: '1.0')]
final readonly class ProvisioningOwner implements PostgresLifecycle
{
    private function __construct(private ClaimWithPool $claims, private ClaimReceiptStore $receipts, private ProvisionJournal $journal, private ?LifecycleJournal $lifecycle = null, private ?RecoveryOperator $recovery = null) {}

    /** Explicit privileged operator surface; every step requires fresh Admission. */
    public function recoveryOperator(): RecoveryOperator
    {
        return $this->recovery ?? throw new RecoveryUnsupported;
    }

    public function claim(ProvisionIntent $intent, OperationKey $key, Admission $admission): OperationReceipt
    {
        return ErrorBoundary::run(fn (): OperationReceipt => $this->claims->claim($intent, $key, $admission), 'effect');
    }

    /** Pre-warm one verified pending database into the pool without binding a tenant signup key. */
    public function fillPool(ProvisionIntent $intent, OperationKey $key, Admission $admission): OperationReceipt
    {
        return ErrorBoundary::run(fn (): OperationReceipt => $this->claims->fill($intent, $key, $admission), 'effect');
    }

    /** Return the least-loaded active cluster with remaining capacity for the given template version, or null if none. */
    public function leastLoadedCluster(int $templateVersion): ?string
    {
        if ($templateVersion < 1) {
            throw new InvalidArgumentException('Template version must be a positive integer.');
        }

        return ErrorBoundary::run(fn (): ?string => $this->claims->leastLoadedCluster($templateVersion), 'query');
    }

    public function queryOperation(OperationRef $ref, Admission $admission): OperationReceipt
    {
        return ErrorBoundary::run(function () use ($ref, $admission): OperationReceipt {
            $admission->assertAllowed('query', $ref->resourceRef);
            $r = $this->lifecycle?->hasOperation($ref->operationId) === true ? $this->lifecycle->query($ref, $admission) : ($this->receipts->hasOperation($ref->operationId) ? $this->receipts->query($ref->operationId, $admission) : $this->journal->query($ref->operationId, $admission));

            return $this->same($ref, $r);
        }, 'query');
    }

    public function reconcile(OperationRef $ref, Admission $admission): OperationReceipt
    {
        return ErrorBoundary::run(function () use ($ref, $admission): OperationReceipt {
            $admission->assertAllowed('reconcile', $ref->resourceRef);
            if ($this->lifecycle?->hasOperation($ref->operationId) === true) {
                return $this->lifecycle->reconcile($ref, $admission);
            }
            $this->journal->assertReference($ref->namespace, $ref->operationId, $ref->resourceRef, $ref->incarnation, $admission, 'reconcile');

            return $this->same($ref, $this->journal->reconcile($ref->operationId, $admission));
        }, 'effect');
    }

    public function cancelIntent(OperationRef $ref, Admission $admission): OperationReceipt
    {
        return ErrorBoundary::run(function () use ($ref, $admission): OperationReceipt {
            $admission->assertAllowed('cancel', $ref->resourceRef);
            if ($this->lifecycle?->hasOperation($ref->operationId) === true) {
                return $this->lifecycle->cancel($ref, $admission);
            }
            $this->journal->assertReference($ref->namespace, $ref->operationId, $ref->resourceRef, $ref->incarnation, $admission, 'cancel');

            return $this->same($ref, $this->journal->cancel($ref->operationId, $admission));
        }, 'effect');
    }

    public function requestExport(ExportIntent $intent, OperationKey $key, Admission $admission): OperationReceipt
    {
        return ErrorBoundary::run(fn (): OperationReceipt => $this->physical()->request($intent, $key, $admission), 'effect');
    }

    public function queryExport(ExportRef $export, Admission $admission): ExportReceipt
    {
        return ErrorBoundary::run(fn (): ExportReceipt => $this->physical()->queryExport($export, $admission), 'query');
    }

    public function requestDelete(DeleteIntent $intent, OperationKey $key, Admission $admission): OperationReceipt
    {
        return ErrorBoundary::run(fn (): OperationReceipt => $this->physical()->request($intent, $key, $admission), 'effect');
    }

    /** Supply the original physical OID retained independently of compensation when a database exists. */
    public function dropUnactivated(
        string $resourceRef,
        string $incarnation,
        OperationKey $claimKey,
        Admission $admission,
        ?string $expectedDatabaseOid = null,
    ): OperationReceipt {
        return ErrorBoundary::run(
            fn (): OperationReceipt => $this->physical()->dropUnactivated($resourceRef, $incarnation, $claimKey, $admission, $expectedDatabaseOid),
            'effect',
        );
    }

    public function admitRecovery(RecoveryIntent $intent, Admission $admission): RecoveryPlan
    {
        return ErrorBoundary::run(fn (): RecoveryPlan => ($this->recovery ?? throw new RecoveryUnsupported)->admit($intent, $admission), 'recovery');
    }

    private function physical(): LifecycleJournal
    {
        return $this->lifecycle ?? throw new UnsupportedProfile;
    }

    private function same(OperationRef $ref, OperationReceipt $receipt): OperationReceipt
    {
        if ($receipt->key?->namespace !== $ref->namespace || $receipt->operationId !== $ref->operationId || $receipt->resourceRef !== $ref->resourceRef || $receipt->incarnation !== $ref->incarnation) {
            throw new OriginalOperationMissing('Operation reference does not match the original.');
        }

        return $receipt;
    }
}
