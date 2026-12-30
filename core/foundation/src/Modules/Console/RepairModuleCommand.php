<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Console;

use FlexCMS\Foundation\Modules\Lifecycle\TransactionalModuleManager;
use Illuminate\Console\Command;

/**
 * Recovers a degraded non-core module after a rolled-back transactional DDL failure.
 */
final class RepairModuleCommand extends Command
{
    protected $signature = 'flex:modules:repair {module : Module composer name}';

    protected $description = 'Reconcile and clear degraded status for a module.';

    public function handle(TransactionalModuleManager $manager): int
    {
        $module = trim($this->argument('module'));
        if ($module === '') {
            $this->error('A valid module composer name is required.');

            return self::FAILURE;
        }

        $manager->repair($module);
        $this->info("Module '{$module}' repaired.");

        return self::SUCCESS;
    }
}
