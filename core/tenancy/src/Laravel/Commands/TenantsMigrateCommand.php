<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel\Commands;

use FlexCMS\Tenancy\Account\Laravel\MigrationWaveOrchestrator;
use Illuminate\Console\Command;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Runs one `root_migration_batches` wave. `-p`/
 * `--skip-failing` are accepted pass-through flags, logged only —
 * {@see MigrationWaveOrchestrator::runBatch()} already never aborts a batch
 * on a single account's failure; the command dispatches migrations sequentially.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class TenantsMigrateCommand extends Command
{
    protected $signature = 'corex:tenancy:migrate {--batch=} {--p=8} {--skip-failing}';

    protected $description = 'Run a migration-wave batch across its target accounts.';

    public function handle(MigrationWaveOrchestrator $orchestrator): int
    {
        $batchId = $this->option('batch');

        if (! is_string($batchId) || $batchId === '') {
            $this->components->error('--batch=<root_migration_batches.id> is required.');

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'corex:tenancy:migrate batch=%s -p=%s skip-failing=%s',
            $batchId,
            (string) $this->option('p'),
            $this->option('skip-failing') ? 'yes' : 'no',
        ));

        $orchestrator->runBatch($batchId);

        return self::SUCCESS;
    }
}
