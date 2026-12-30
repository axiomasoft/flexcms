<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bulk\Internal\Commands;

use FlexCMS\Foundation\Context\Contracts\DataScopeFactory;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Contracts\WorkScopeRunner;
use FlexCMS\Foundation\Context\Exceptions\CentralContextException;
use FlexCMS\Foundation\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Foundation\Context\Exceptions\ScopeStale;
use FlexCMS\Operations\Bulk\Internal\BulkWorker;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/** @internal Runs one leased bulk step in the already restored tenant. */
#[Internal]
final class WorkBulkOperations extends Command
{
    protected $signature = 'corex:operations:bulk-work {--worker=api-bulk : Lease owner for one bounded step}';

    protected $description = 'Claim and advance one durable bulk operation';

    public function handle(): int
    {
        try {
            $scope = $this->laravel->make(DataScopeFactory::class)->forCurrentPrincipal($this->laravel->make(TenantContextResolver::class)->current());
        } catch (CentralContextException|ScopeContextMismatch|ScopeStale) {
            $this->components->warn('No trusted tenant scope is active.');

            return self::SUCCESS;
        }

        $this->laravel->make(WorkScopeRunner::class)->run($scope, fn () => $this->laravel->make(BulkWorker::class)->workOnce($scope));

        return self::SUCCESS;
    }
}
