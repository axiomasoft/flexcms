<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;

/** @internal Coordinates catalog and target cluster advisory fences around physical lifecycle DDL. */
#[Internal]
final readonly class DualFence
{
    public function __construct(
        private Connection $catalog,
        private ClusterTargets $targets,
    ) {}

    /**
     * Acquires the catalog fence, optionally checks for early completion under it, opens the cluster
     * target connection, acquires the target fence, and executes $work with a combined fence callback.
     *
     * @template T
     *
     * @param  Closure(Connection, Closure(): void): T  $work
     * @param  (Closure(Closure(): void): ?T)|null  $beforeTarget
     * @return T
     */
    public function run(string $clusterId, string $databaseName, Closure $work, ?Closure $beforeTarget = null): mixed
    {
        return new PhysicalFence($this->catalog)->run($databaseName, function (Closure $catalogFence) use ($clusterId, $databaseName, $work, $beforeTarget): mixed {
            $catalogFence();
            if ($beforeTarget !== null) {
                $early = $beforeTarget($catalogFence);
                if ($early !== null) {
                    return $early;
                }
            }

            return $this->targets->run(
                $clusterId,
                fn (Connection $target): mixed => PhysicalFence::runTarget(
                    $target,
                    $this->catalog,
                    $databaseName,
                    static function (Closure $targetFence) use ($catalogFence, $target, $work): mixed {
                        $both = static function () use ($catalogFence, $targetFence): void {
                            $catalogFence();
                            $targetFence();
                        };
                        $both();

                        return $work($target, $both);
                    },
                ),
            );
        });
    }
}
