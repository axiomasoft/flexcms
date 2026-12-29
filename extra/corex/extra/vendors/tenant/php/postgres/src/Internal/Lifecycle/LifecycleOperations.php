<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\OriginalOperationMissing;
use Tenant\Postgres\Exceptions\RecoveryUnsupported;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\OperationRef;

/**
 * Row access shared by the lifecycle journal and the unactivated-drop compensation: the operations table,
 * receipts built from its rows, the bound resource check, the recovery-anchor history and fault checkpoints.
 */
#[Internal]
final readonly class LifecycleOperations
{
    /** @param ?Closure(string,object):void $checkpoint Fault observation seam; never an effect executor. */
    public function __construct(
        private Connection $connection,
        private ?RecoveryAnchor $anchor = null,
        private ?Closure $checkpoint = null,
    ) {}

    public function hasAnchor(): bool
    {
        return $this->anchor !== null;
    }

    public function releaseDatabaseCapacity(object $resource): void
    {
        $clusterId = DbRow::str($resource, 'cluster_id');
        $released = $this->connection->table('tenant_pg_clusters')->where('id', $clusterId)->where('database_count', '>', 0)->decrement('database_count');
        if ($released !== 1) {
            throw new ClaimUnavailable('Cluster capacity cannot be released.');
        }
    }

    public function resource(object $r, bool $allowDeleted = false): object
    {
        $resource = $this->connection->table('tenant_pg_resources')->where('resource_ref', DbRow::str($r, 'resource_ref'))->first();
        if ($resource === null || (! $allowDeleted && DbRow::raw($resource, 'deleted_at') !== null)) {
            throw new ContextUnavailable;
        }
        if (DbRow::str($resource, 'incarnation') !== DbRow::str($r, 'incarnation')) {
            throw new StaleIncarnation;
        }
        if (DbRow::str($resource, 'route_revision') !== DbRow::str($r, 'route_revision')) {
            throw new StaleRoute;
        }
        if (DbRow::str($resource, 'cluster_id') !== DbRow::str($r, 'cluster_id')
            || DbRow::str($resource, 'database_name') !== DbRow::str($r, 'database_name')
            || DbRow::str($resource, 'recovery_generation') !== DbRow::str($r, 'recovery_generation')) {
            throw new ResourceQuarantined;
        }

        return $resource;
    }

    public function history(): string
    {
        return AnchorHistory::assertCurrent($this->connection, $this->recoveryAnchor());
    }

    public function table(): Builder
    {
        return $this->connection->table('tenant_pg_lifecycle_operations');
    }

    public function find(string $id): object
    {
        return $this->table()->where('id', $id)->first() ?? throw new OriginalOperationMissing('Original operation not found');
    }

    public function reference(OperationReceipt $r): OperationRef
    {
        $key = $r->key ?? throw new OriginalOperationMissing('Operation key is missing.');

        return new OperationRef($key->namespace, $r->operationId, $r->resourceRef, $r->incarnation);
    }

    public function receipt(object $r): OperationReceipt
    {
        return OperationReceiptMapper::fromLifecycleRow($r);
    }

    public function checkpoint(string $point, object $r): void
    {
        if ($this->checkpoint !== null) {
            ($this->checkpoint)($point, $r);
        }
    }

    public function recoveryAnchor(): RecoveryAnchor
    {
        return $this->anchor ?? throw new RecoveryUnsupported('recovery_unsupported: external anchor required');
    }
}
