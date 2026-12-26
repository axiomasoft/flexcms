<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Console;

use FlexCMS\Delivery\Release\ReleaseException;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Extensions\ApplyPackage;
use FlexCMS\Extensions\ClaimRequest;
use FlexCMS\Sites\Denied;
use Illuminate\Console\Command;
use Throwable;

final class RunRequests extends Command
{
    protected $signature = 'flex:extensions:run {--once}';

    protected $description = 'Apply pending declarative site packages';

    public function handle(ClaimRequest $leases, ApplyPackage $apply): int
    {
        try {
            $until = microtime(true) + 20;
            do {
                if (class_exists(WriteBarrier::class)) {
                    (new WriteBarrier)->assertWritable();
                }
                $claim = $leases->next();
                if (! $claim) {
                    $this->line('idle');
                    break;
                }
                $apply->handle($claim);
                $this->line('enabled');
            } while (! $this->option('once') && microtime(true) < $until);

            return self::SUCCESS;
        } catch (Throwable $e) {
            if ($e instanceof ReleaseException && $e->reasonCode === 'write_barrier_active') {
                $this->error('write_barrier_active');

                return self::FAILURE;
            }
            $this->error($e instanceof Denied && $e->getMessage() === 'lease_lost' ? 'lease_lost' : 'extension_failed');

            return self::FAILURE;
        }
    }
}
