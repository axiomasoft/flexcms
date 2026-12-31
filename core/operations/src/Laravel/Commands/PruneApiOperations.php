<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel\Commands;

use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Operations\Bulk\Internal\BulkRetention;
use Flex\Operations\Cost\Internal\BudgetRetention;
use Flex\Operations\Idempotency\Contracts\IdempotencyStore;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/**
 * Bounded retention pass for bulk results and shared budgets.
 *
 * Tenant rows are pruned only for an already restored scope. The scope payload
 * is not used to open another database.
 */
#[Internal]
final class PruneApiOperations extends Command
{
    protected $signature = 'corex:operations:prune
        {--max=100 : Maximum rows in this pass}';

    protected $description = 'Prune expired CoreX API bulk results and budget reservations.';

    public function handle(BudgetRetention $budget): int
    {
        $max = (int) $this->option('max');

        if ($max < 1 || $max > 100) {
            $this->components->error('The --max option must be between 1 and 100.');

            return self::INVALID;
        }

        $abandoned = $budget->abandonExpired($max);
        $reservations = $budget->pruneTerminal($max);
        $buckets = $budget->forgetIdleBuckets($max);

        try {
            $scope = $this->laravel->make(DataScopeFactory::class)->forCurrentPrincipal($this->laravel->make(TenantContextResolver::class)->current());
        } catch (CentralContextException|ScopeContextMismatch|ScopeStale) {
            $this->components->warn('No trusted tenant scope is active.');
            $this->components->info("Budget retention: abandoned {$abandoned}, pruned {$reservations}, idle buckets {$buckets}.");

            return self::SUCCESS;
        }

        $bulkResult = $this->laravel->make(WorkScopeRunner::class)->run(
            $scope,
            fn (): array => [
                'bulk' => $this->laravel->make(BulkRetention::class)->prune(scope: $scope, limit: $max),
                'idempotency' => $this->laravel->bound(IdempotencyStore::class)
                    ? $this->laravel->make(IdempotencyStore::class)->prune()
                    : 0,
            ],
        );
        $this->components->info(sprintf(
            'API retention: bulk cleared %d removed %d; idempotency pruned %d; budget abandoned %d pruned %d idle buckets %d.',
            $bulkResult['bulk']['cleared'],
            $bulkResult['bulk']['removed'],
            $bulkResult['idempotency'],
            $abandoned,
            $reservations,
            $buckets,
        ));

        return self::SUCCESS;
    }
}
