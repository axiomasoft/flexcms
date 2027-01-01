<?php

declare(strict_types=1);

namespace Flex\Extensions\Console;

use Flex\Extensions\ApplyPackage;
use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Data\PackageLease;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\Models\StaffUser;
use Flex\System\Release\ReleaseException;
use Illuminate\Console\Command;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use Throwable;

final class RunRequests extends Command
{
    #[\Override]
    protected $signature = 'flex:extensions:run {--once} {--installation=} {--epoch=}';

    #[\Override]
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
                $claim = $leases->next($installationId, $restoreEpoch);
                if (! $claim instanceof PackageLease) {
                    $this->line('idle');
                    break;
                }

                $intent = $claim->intent;
                $ctx = new ExecutionContext(
                    installationId: $intent->installationId,
                    tenantId: $intent->installationId,
                    isolationMode: IsolationMode::Single,
                    scope: new ScopeDimension($intent->installationId, 'site', $intent->siteId),
                    locale: 'ru',
                    channel: 'cli',
                    restoreEpoch: $intent->restoreEpoch,
                    appId: $configured->appId ?? ExecutionContext::defaultAppIdForInstallation($intent->installationId),
                );

                $subjectId = $intent->subjectId;
                $actor = is_string($subjectId) && $subjectId !== ''
                    ? StaffUser::query()
                        ->whereKey($subjectId)
                        ->where('installation_id', $intent->installationId)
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
