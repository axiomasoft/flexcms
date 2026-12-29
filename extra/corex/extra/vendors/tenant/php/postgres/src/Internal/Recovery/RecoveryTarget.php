<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Recovery;

use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\ResourceStatus;

/** @internal Claims the frozen physical route and its capacity in one catalog transaction. */
#[Internal]
final readonly class RecoveryTarget
{
    public const array ELIGIBLE = [ResourceStatus::Deleted->value, ResourceStatus::Quarantined->value, ResourceStatus::Recovering->value];

    public function __construct(private Connection $catalog) {}

    public function claim(object $row, string $incarnation, string $revision, string $generation): void
    {
        $this->catalog->transaction(function () use ($row, $incarnation, $revision, $generation): void {
            $released = DbRow::bool($row, 'capacity_released');
            $updated = $this->catalog->table('tenant_pg_resources')
                ->where('resource_ref', DbRow::str($row, 'resource_ref'))
                ->where('incarnation', DbRow::str($row, 'incarnation'))
                ->where('cluster_id', DbRow::str($row, 'cluster_id'))
                ->where('database_name', DbRow::str($row, 'database_name'))
                ->where('route_revision', DbRow::optStr($row, 'route_revision'))
                ->where('recovery_generation', DbRow::optStr($row, 'recovery_generation'))
                ->where('capacity_released', $released)
                ->whereIn('status', self::ELIGIBLE)
                ->update(['status' => ResourceStatus::Recovering->value, 'incarnation' => $incarnation, 'route_revision' => $revision, 'recovery_generation' => $generation, 'capacity_released' => false]);
            if ($updated !== 1) {
                throw new ResourceQuarantined('Recovery target changed.');
            }
            if ($released && $this->catalog->table('tenant_pg_clusters')->where('id', DbRow::str($row, 'cluster_id'))
                ->whereColumn('database_count', '<', 'capacity')->increment('database_count') !== 1) {
                throw new ResourceQuarantined('Cluster capacity is unavailable for the recovery target.');
            }
        });
    }
}
