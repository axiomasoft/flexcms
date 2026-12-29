<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Illuminate\Database\Connection;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Lifecycle\LifecycleLockStrategy;

/**
 * PostgreSQL transaction-scoped advisory lock strategy (`pg_advisory_xact_lock`).
 */
#[Internal]
final readonly class PostgresAdvisoryLockStrategy implements LifecycleLockStrategy
{
    public function acquire(Connection $connection, string $lockKey, string $module): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException(sprintf(
                'PostgresAdvisoryLockStrategy requires the pgsql driver, got [%s].',
                $connection->getDriverName(),
            ));
        }

        $connection->statement('select pg_advisory_xact_lock(hashtext(?))', [$lockKey]);
        $connection->statement('select pg_advisory_xact_lock(hashtext(?))', [$module]);
    }
}
