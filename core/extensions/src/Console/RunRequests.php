<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Console;

use FlexCMS\Extensions\ApplyPackage;
use FlexCMS\Extensions\ClaimRequest;
use FlexCMS\Extensions\Exceptions\ExtensionException;
use FlexCMS\System\Release\ReleaseException;
use FlexCMS\System\Release\WriteBarrier;
use Illuminate\Console\Command;
use Throwable;

final class RunRequests extends Command
{
    protected $signature = 'flex:extensions:run {--once} {--installation=} {--epoch=}';

    protected $description = 'Apply pending declarative site packages';

    public function handle(ClaimRequest $leases, ApplyPackage $apply): int
    {
        try {
            $installation = $this->option('installation');
            $epoch = $this->option('epoch');
            $installationId = is_string($installation) && $installation !== '' ? $installation : null;
            $restoreEpoch = is_string($epoch) && $epoch !== '' ? $epoch : null;

            $until = microtime(true) + ClaimRequest::HEARTBEAT_INTERVAL_SECONDS;
            do {
                (new WriteBarrier)->assertWritable();
                $claim = $leases->next($installationId, $restoreEpoch);
                if (! $claim instanceof \stdClass) {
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
            $this->error($e instanceof ExtensionException && $e->errorCode === 'lease_lost' ? 'lease_lost' : 'extension_failed');

            return self::FAILURE;
        }
    }
}
