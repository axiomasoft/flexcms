<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Illuminate\Database\Connection;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Lifecycle\LifecycleLockStrategy;

/**
 * Portable transaction-scoped lock strategy: uses PostgreSQL advisory xact locks on `pgsql`,
 * relies on SQLite's single-writer transaction serialization on `sqlite`, and takes a transaction-scoped
 * `FOR UPDATE` row lock on `mysql`/`mariadb` when running in `schema_set_managed` mode.
 */
#[Internal]
final readonly class PortableLifecycleLockStrategy implements LifecycleLockStrategy
{
    public function __construct(
        private string $modulesTable = 'mod_modules',
        private string $ddlMode = DatabaseModuleLifecycle::DDL_MODE_RUNTIME,
        private PostgresAdvisoryLockStrategy $postgres = new PostgresAdvisoryLockStrategy,
    ) {}

    public function acquire(Connection $connection, string $lockKey, string $module): void
    {
        $driver = $connection->getDriverName();

        if ($driver === 'pgsql') {
            $this->postgres->acquire($connection, $lockKey, $module);

            return;
        }

        if ($this->ddlMode !== DatabaseModuleLifecycle::DDL_MODE_SCHEMA_SET_MANAGED) {
            throw new LogicException(sprintf(
                'Runtime DDL module lifecycle requires PostgreSQL (got [%s]); switch to schema_set_managed mode or bind a custom %s.',
                $driver,
                LifecycleLockStrategy::class,
            ));
        }

        if ($driver === 'sqlite') {
            // SQLite serializes writers at the transaction level; no additional lock statement is needed.
            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $connection->table($this->modulesTable)
                ->where('name', $module)
                ->lockForUpdate()
                ->first();

            return;
        }

        throw new LogicException(sprintf(
            'Unsupported database driver [%s] for module lifecycle locking; bind a custom %s.',
            $driver,
            LifecycleLockStrategy::class,
        ));
    }
}
