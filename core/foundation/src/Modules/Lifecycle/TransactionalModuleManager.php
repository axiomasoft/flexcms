<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Lifecycle;

use Closure;
use FlexCMS\Foundation\Modules\Contracts\ModuleStateStore;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Coordinates single-transaction PG 17 DDL activation and non-core degraded quarantine / repair.
 */
final readonly class TransactionalModuleManager
{
    public function __construct(
        private LifecycleLockStrategy $locks,
        private ModuleStateStore $stateStore,
    ) {}

    /**
     * Runs module DDL under pg_try_advisory_xact_lock inside one PostgreSQL transaction.
     * On failure all DDL is rolled back; non-core modules are transitioned to 'degraded'.
     *
     * @param  Closure(Connection): void  $migrationRunner
     */
    public function enableWithMigration(
        string $module,
        Closure $migrationRunner,
        bool $isCore = false,
        ?Connection $connection = null,
    ): void {
        try {
            $this->locks->withXactLock(
                key: 'flex:module:'.$module,
                fn: static function (Connection $conn) use ($migrationRunner): void {
                    $migrationRunner($conn);
                },
                connection: $connection,
            );
            $this->stateStore->setModuleState($module, 'enabled');
        } catch (Throwable $exception) {
            if (! $isCore) {
                $this->stateStore->setModuleState($module, 'degraded');
            }

            throw $exception;
        }
    }

    /**
     * Clears 'degraded' status for a module and optionally runs a repair callback under lock.
     *
     * @param  (Closure(Connection): void)|null  $recoveryRunner
     */
    public function repair(
        string $module,
        ?Closure $recoveryRunner = null,
        ?Connection $connection = null,
    ): void {
        if ($recoveryRunner instanceof Closure) {
            $this->locks->withXactLock(
                key: 'flex:module:'.$module,
                fn: static function (Connection $conn) use ($recoveryRunner): void {
                    $recoveryRunner($conn);
                },
                connection: $connection,
            );
            $this->stateStore->setModuleState($module, 'enabled');

            return;
        }

        $this->stateStore->setModuleState($module, 'available');
    }
}
