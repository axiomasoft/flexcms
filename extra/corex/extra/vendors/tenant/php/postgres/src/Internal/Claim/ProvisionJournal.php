<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Claim;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Tenant\Postgres\Admission;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Contracts\Provisioning\TemplateIntegrityVerifier as TemplateIntegrityVerifierContract;
use Tenant\Postgres\Data\Provisioning\ClaimRequest;
use Tenant\Postgres\Data\Provisioning\ResourceSnapshot;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\OriginalOperationMissing;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\Internal\Database\TemplateClonePostgreSQLManager;
use Tenant\Postgres\Internal\Database\TemplateIntegrityVerifier;
use Tenant\Postgres\Internal\Lifecycle\OperationReceiptMapper;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\ProvisionIntent;
use Throwable;

/** A single original provision attempt; unknown DDL is never automatically repeated. */
#[Internal]
final readonly class ProvisionJournal
{
    private ?TemplateIntegrityVerifier $accountIntegrity;

    /** @param Closure(ResourceSnapshot): void $verifyBinding */
    public function __construct(
        private Connection $connection,
        private TemplateIntegrityVerifierContract $integrity,
        private Closure $verifyBinding,
        private ?RecoveryAnchor $anchor = null,
        ?TemplateIntegrityVerifier $accountIntegrity = null,
    ) {
        $this->accountIntegrity = $accountIntegrity ?? ($integrity instanceof TemplateIntegrityVerifier ? $integrity : null);
    }

    public function register(
        ProvisionIntent $intent,
        OperationKey $key,
        ResourceSnapshot $snapshot,
        string $templateDatabase,
        Admission $admission,
        ?string $verifiedGeneration = null,
    ): OperationReceipt {
        $admission->assertAllowed('provision', $intent->hostIntentRef);
        if ($snapshot->clusterId !== $intent->clusterId || $snapshot->templateVersion !== $intent->templateVersion) {
            throw new ClaimConflict('Snapshot differs from intent.');
        }
        foreach ([$snapshot->databaseName, $templateDatabase] as $identifier) {
            if (! PostgresIdentifier::isValid($identifier)) {
                throw new ClaimConflict('Invalid database identifier.');
            }
        }
        $keyHash = $key->storageKey();
        $digest = $intent->digest();

        return $this->connection->transaction(function () use ($intent, $key, $snapshot, $templateDatabase, $keyHash, $digest, $verifiedGeneration): OperationReceipt {
            OperationKeys::lock($this->connection, $key, false);
            $generation = $this->anchor !== null
                ? ($verifiedGeneration ?? AnchorHistory::assertCurrent($this->connection, $this->anchor))
                : null;
            $r = $this->connection->table('tenant_pg_provision_attempts')->where('key_hash', $keyHash)->lockForUpdate()->first();
            if ($r !== null) {
                if (DbRow::str($r, 'key_namespace') !== $key->namespace
                    || DbRow::str($r, 'operation_key') !== $key->key
                    || ! hash_equals(DbRow::str($r, 'intent_digest'), $digest)
                    || DbRow::str($r, 'resource_ref') !== $snapshot->resourceRef
                    || DbRow::str($r, 'incarnation') !== $snapshot->incarnation
                    || DbRow::str($r, 'database_name') !== $snapshot->databaseName
                    || DbRow::str($r, 'template_database') !== $templateDatabase) {
                    throw new ClaimConflict('Original provision target differs.');
                }

                return $this->receipt($r);
            }
            $r = ['id' => (string) Str::uuid7(), 'key_hash' => $keyHash, 'key_namespace' => $key->namespace, 'operation_key' => $key->key, 'intent_digest' => $digest, 'host_intent_ref' => $intent->hostIntentRef, 'resource_ref' => $snapshot->resourceRef, 'incarnation' => $snapshot->incarnation, 'cluster_id' => $intent->clusterId, 'template_id' => $intent->templateId, 'template_version' => $intent->templateVersion, 'manifest_hash' => $intent->manifestHash, 'template_database' => $templateDatabase, 'database_name' => $snapshot->databaseName, 'status' => OperationStatus::Accepted->value, 'attempt_generation' => 0, 'receipt_version' => 1, 'observed_effect' => ObservedEffect::None->value, 'cancel_requested' => false];
            if ($this->anchor !== null) {
                AnchorHistory::remember($this->connection, $this->anchor, 'tenant_pg_provision_attempts', $r, $generation);
            }
            $this->connection->table('tenant_pg_provision_attempts')->insert($r);

            return $this->receipt((object) $r);
        });
    }

    /** @param Closure(Closure(): void): mixed $clonerFactory Receives the session-fence assertion. */
    public function execute(string $id, Admission $admission, Closure $clonerFactory): OperationReceipt
    {
        $row = $this->find($id);
        $admission->assertAllowed('provision', DbRow::str($row, 'host_intent_ref'));
        $templateDatabase = DbRow::str($row, 'template_database');

        return $this->withFence($row, function (Closure $fence) use ($id, $row, $templateDatabase, $clonerFactory): OperationReceipt {
            $fence();
            $this->verifyTemplate($row);
            $fence();
            $this->connection->transaction(function () use ($id): void {
                $attempt = $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->lockForUpdate()->first();
                if ($attempt === null || DbRow::str($attempt, 'status') !== OperationStatus::Accepted->value || DbRow::bool($attempt, 'cancel_requested')) {
                    throw new ClaimUnavailable('Attempt already submitted; reconcile original operation.');
                }
                $this->assertResourceProvisioningEligible($attempt);
                $updated = $this->connection->table('tenant_pg_provision_attempts')
                    ->where('id', $id)
                    ->where('status', OperationStatus::Accepted->value)
                    ->where('cancel_requested', false)
                    ->update(['status' => OperationStatus::Running->value, 'attempt_generation' => 1, 'receipt_version' => DbRow::int($attempt, 'receipt_version') + 1]);
                if ($updated !== 1) {
                    throw new ClaimUnavailable('Attempt already submitted; reconcile original operation.');
                }
            });
            try {
                $cloner = $clonerFactory($fence);
                if (! $cloner instanceof TemplateClonePostgreSQLManager || ! $cloner->usesConnection($this->connection) || ! $cloner->usesFence($fence)) {
                    throw new ClaimUnavailable('DDL session mismatch.');
                }
                $cloner->createOrVerify($this->snapshot($row), $templateDatabase);
                $fence();
                ($this->verifyBinding)($this->snapshot($row));
                $fence();
                $this->connection->transaction(function () use ($id): void {
                    $current = $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->lockForUpdate()->first();
                    if ($current === null || DbRow::str($current, 'status') !== OperationStatus::Running->value || DbRow::int($current, 'attempt_generation') !== 1) {
                        throw new ClaimUnavailable('Attempt changed before publication.');
                    }
                    $this->assertResourceProvisioningEligible($current);
                    $cancel = DbRow::bool($current, 'cancel_requested');
                    $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->update(['status' => $cancel ? OperationStatus::Cancelled->value : OperationStatus::Succeeded->value, 'observed_effect' => $cancel ? ObservedEffect::Quarantined->value : ObservedEffect::Verified->value, 'receipt_version' => DbRow::int($current, 'receipt_version') + 1]);
                });
            } catch (Throwable $failure) {
                // If the connection disappeared, a running row itself means unknown.
                try {
                    $this->markUnknown($id, expectedAttemptGeneration: 1);
                } catch (Throwable) {
                }
                throw $failure;
            }

            return $this->receipt($this->find($id));
        });
    }

    public function assertReference(string $namespace, string $id, string $resourceRef, string $incarnation, Admission $admission, string $purpose): void
    {
        $row = $this->find($id);
        $admission->assertAllowed($purpose, DbRow::str($row, 'host_intent_ref'));
        if (DbRow::str($row, 'key_namespace') !== $namespace || DbRow::str($row, 'resource_ref') !== $resourceRef || DbRow::str($row, 'incarnation') !== $incarnation) {
            throw new OriginalOperationMissing('Operation reference does not match the original.');
        }
    }

    public function query(string $id, Admission $admission): OperationReceipt
    {
        $row = $this->find($id);
        $admission->assertAllowed('query', DbRow::str($row, 'host_intent_ref'));
        if (DbRow::str($row, 'status') === OperationStatus::Succeeded->value) {
            $this->verifyTemplate($row);
            $this->accountIntegrity?->verifyAccount($this->snapshot($row));
            ($this->verifyBinding)($this->snapshot($row));
        }

        return $this->receipt($row);
    }

    /** A cancellation request is durable even while a physical backend holds the fence. */
    public function cancel(string $id, Admission $admission): OperationReceipt
    {
        $row = $this->find($id);
        $admission->assertAllowed('cancel', DbRow::str($row, 'host_intent_ref'));

        return $this->connection->transaction(function () use ($id): OperationReceipt {
            $row = $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->lockForUpdate()->first();
            if ($row === null) {
                throw new OriginalOperationMissing('Operation not found.');
            }
            $status = DbRow::str($row, 'status');
            if ($status === OperationStatus::Cancelled->value || DbRow::bool($row, 'cancel_requested')) {
                return $this->receipt($row);
            }
            if ($status === OperationStatus::Succeeded->value) {
                throw new ClaimUnavailable('Completed operation cannot be cancelled.');
            }
            if (! in_array($status, [OperationStatus::Accepted->value, OperationStatus::Running->value, OperationStatus::Unknown->value], true)) {
                throw new ClaimUnavailable('Operation cannot be cancelled.');
            }
            $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->update(['status' => $status === OperationStatus::Accepted->value ? OperationStatus::Cancelled->value : $status, 'cancel_requested' => true, 'receipt_version' => DbRow::int($row, 'receipt_version') + 1]);

            return $this->receipt($this->find($id));
        });
    }

    /** Only verifies an existing original resource. Missing or unverified effects remain unknown. */
    public function reconcile(string $id, Admission $admission): OperationReceipt
    {
        $row = $this->find($id);
        $admission->assertAllowed('reconcile', DbRow::str($row, 'host_intent_ref'));

        return $this->withFence($row, function (Closure $fence) use ($id): OperationReceipt {
            $r = $this->find($id);
            $status = DbRow::str($r, 'status');
            if ($status === OperationStatus::Succeeded->value) {
                $fence();
                $this->verifyTemplate($r);
                $this->accountIntegrity?->verifyAccount($this->snapshot($r));
                ($this->verifyBinding)($this->snapshot($r));
                $fence();

                return $this->receipt($r);
            }
            if (! in_array($status, [OperationStatus::Running->value, OperationStatus::Unknown->value], true)) {
                throw new ClaimUnavailable('No submitted attempt to reconcile.');
            }
            try {
                $fence();
                $this->verifyTemplate($r);
                $this->accountIntegrity?->verifyAccount($this->snapshot($r));
                ($this->verifyBinding)($this->snapshot($r));
                $fence();
            } catch (Throwable) {
                $this->markUnknown($id);

                return $this->receipt($this->find($id));
            }
            $expectedAttemptGeneration = DbRow::int($r, 'attempt_generation');
            $this->connection->transaction(function () use ($id, $expectedAttemptGeneration): void {
                $current = $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->lockForUpdate()->first();
                if ($current === null || ! DbRow::operationStatus($current)->isInFlight() || DbRow::int($current, 'attempt_generation') !== $expectedAttemptGeneration) {
                    throw new ClaimUnavailable('Attempt changed during reconciliation.');
                }
                $this->assertResourceProvisioningEligible($current);
                $cancel = DbRow::bool($current, 'cancel_requested');
                $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->update(['status' => $cancel ? OperationStatus::Cancelled->value : OperationStatus::Succeeded->value, 'observed_effect' => $cancel ? ObservedEffect::Quarantined->value : ObservedEffect::Verified->value, 'receipt_version' => DbRow::int($current, 'receipt_version') + 1]);
            });

            return $this->receipt($this->find($id));
        });
    }

    private function markUnknown(string $id, ?int $expectedAttemptGeneration = null): void
    {
        $this->connection->transaction(function () use ($id, $expectedAttemptGeneration): void {
            $current = $this->connection->table('tenant_pg_provision_attempts')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();
            if ($current === null) {
                return;
            }
            $status = DbRow::str($current, 'status');
            if ($expectedAttemptGeneration !== null) {
                if ($status !== OperationStatus::Running->value || DbRow::int($current, 'attempt_generation') !== $expectedAttemptGeneration) {
                    return;
                }
            } elseif (! in_array($status, [OperationStatus::Running->value, OperationStatus::Unknown->value], true)) {
                return;
            }
            $this->connection->table('tenant_pg_provision_attempts')
                ->where('id', $id)
                ->update([
                    'status' => OperationStatus::Unknown->value,
                    'receipt_version' => DbRow::int($current, 'receipt_version') + 1,
                ]);
        });
    }

    private function assertResourceProvisioningEligible(object $attempt): void
    {
        $resource = $this->connection->table('tenant_pg_resources')
            ->where('resource_ref', DbRow::str($attempt, 'resource_ref'))
            ->lockForUpdate()
            ->first();
        if ($resource === null
            || DbRow::raw($resource, 'deleted_at') !== null
            || DbRow::str($resource, 'status') !== ResourceStatus::Provisioning->value
            || DbRow::str($resource, 'incarnation') !== DbRow::str($attempt, 'incarnation')
            || DbRow::str($resource, 'cluster_id') !== DbRow::str($attempt, 'cluster_id')
            || DbRow::str($resource, 'database_name') !== DbRow::str($attempt, 'database_name')
            || (property_exists($resource, 'capacity_released') && DbRow::bool($resource, 'capacity_released'))) {
            throw new ResourceQuarantined('Provisioning resource is no longer eligible for physical creation.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Closure(): void): T  $work
     * @return T
     */
    private function withFence(object $row, Closure $work): mixed
    {
        return new PhysicalFence($this->connection)->run(DbRow::str($row, 'database_name'), $work);
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    private function verifyTemplate(object $r): void
    {
        if ($this->anchor !== null) {
            $generation = AnchorHistory::assertCurrent($this->connection, $this->anchor);
            if ($this->connection->table('tenant_pg_resources')->where('resource_ref', DbRow::str($r, 'resource_ref'))->value('recovery_generation') !== $generation) {
                throw new ClaimUnavailable('Stale recovery generation.');
            }
        }
        $q = $this->integrity->qualify(new ClaimRequest('reconcile', DbRow::str($r, 'cluster_id'), DbRow::str($r, 'template_id'), DbRow::str($r, 'intent_digest')));
        if ($q->templateVersion !== DbRow::int($r, 'template_version') || ! hash_equals(DbRow::str($r, 'manifest_hash'), $q->artifactDigest)) {
            throw new ClaimUnavailable('Frozen template proof changed.');
        }
    }

    private function find(string $id): object
    {
        return $this->connection->table('tenant_pg_provision_attempts')->where('id', $id)->first() ?? throw new OriginalOperationMissing('Operation not found.');
    }

    private function snapshot(object $r): ResourceSnapshot
    {
        return new ResourceSnapshot(
            DbRow::str($r, 'resource_ref'),
            DbRow::str($r, 'incarnation'),
            DbRow::int($r, 'template_version'),
            DbRow::str($r, 'cluster_id'),
            DbRow::str($r, 'database_name'),
        );
    }

    private function receipt(object $r): OperationReceipt
    {
        return OperationReceiptMapper::fromProvisionRow($r);
    }
}
