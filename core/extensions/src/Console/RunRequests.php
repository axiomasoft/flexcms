<?php

declare(strict_types=1);

namespace Flex\Extensions\Console;

use Flex\Extensions\ApplyPackage;
use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\Models\StaffUser;
use Flex\System\Release\ReleaseException;
use Flex\System\Release\WriteBarrier;
use Illuminate\Console\Command;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use Throwable;

final class RunRequests extends Command
{
    protected $signature = 'flex:extensions:run {--once} {--installation=} {--epoch=}';

    protected $description = 'Apply pending declarative site packages';

    public function handle(
        ClaimRequest $leases,
        ApplyPackage $apply,
        ExecutionContextRunner $runner,
        ConfiguredInstallation $configured,
        WorkAuthentication $workAuth,
    ): int {
        try {
            $installation = $this->option('installation');
            $epoch = $this->option('epoch');
            $installationId = is_string($installation) && $installation !== '' ? $installation : $configured->installationId;
            $restoreEpoch = is_string($epoch) && $epoch !== '' ? $epoch : $configured->restoreEpoch;

            if ($installationId === '' || $restoreEpoch === '' || preg_match('/\A[0-9a-f]{64}\z/D', $restoreEpoch) !== 1) {
                $this->error('missing_installation_or_epoch');

                return self::FAILURE;
            }

            $until = microtime(true) + ClaimRequest::HEARTBEAT_INTERVAL_SECONDS;
            do {
                (new WriteBarrier)->assertWritable();
                $claim = $leases->next($installationId, $restoreEpoch);
                if (! $claim instanceof \stdClass) {
                    $this->line('idle');
                    break;
                }

                $claimInstallationId = $claim->installation_id ?? null;
                $claimSiteId = $claim->site_id ?? null;
                $claimEpoch = $claim->restore_epoch ?? null;
                if (! is_string($claimInstallationId) || $claimInstallationId === ''
                    || ! is_string($claimSiteId) || $claimSiteId === ''
                    || ! is_string($claimEpoch) || $claimEpoch === '') {
                    $apply->handle($claim);

                    continue;
                }

                $ctx = new ExecutionContext(
                    installationId: $claimInstallationId,
                    tenantId: $claimInstallationId,
                    isolationMode: IsolationMode::Single,
                    scope: new ScopeDimension($claimInstallationId, 'site', $claimSiteId),
                    locale: 'ru',
                    channel: 'cli',
                    restoreEpoch: $claimEpoch,
                    appId: $configured->appId ?? ExecutionContext::defaultAppIdForInstallation($claimInstallationId),
                );

                $subjectId = $claim->subject_id ?? null;
                $actor = is_string($subjectId) && $subjectId !== ''
                    ? StaffUser::query()
                        ->whereKey($subjectId)
                        ->where('installation_id', $claimInstallationId)
                        ->first()
                    : null;

                $runner->run($ctx, new Purpose('extensions:apply'), static function (ExecutionContext $activeCtx) use ($apply, $claim, $actor, $workAuth): void {
                    $workAuth->run($actor, static function () use ($apply, $claim, $activeCtx, $actor): void {
                        $apply->handle($claim, $activeCtx, $actor);
                    });
                });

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
