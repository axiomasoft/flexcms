<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Packman;

use FlexCMS\Extensions\ClaimRequest;
use FlexCMS\Extensions\Exceptions\ExtensionException;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Enums\Lifecycle\ModuleState;

final class EnsureHandler
{
    public function handle(\stdClass $claim, ?ConnectionInterface $db = null): void
    {
        $conn = $db ?? DB::connection();
        $renewAt = microtime(true) + ClaimRequest::HEARTBEAT_INTERVAL_SECONDS;
        while (! (bool) ($conn->selectOne("select pg_try_advisory_lock(hashtext('extensions.handler')) as acquired", [], false)->acquired ?? false)) {
            usleep(100000);
            if (microtime(true) >= $renewAt) {
                app(ClaimRequest::class)->renew($claim, $conn);
                $renewAt = microtime(true) + ClaimRequest::HEARTBEAT_INTERVAL_SECONDS;
            }
        }
        try {
            app(ClaimRequest::class)->renew($claim, $conn);
            if (! $this->enabled()) {
                $workerId = is_string($claim->subject_id ?? null) ? $claim->subject_id : '';
                if ($workerId === '') {
                    throw new ExtensionException('handler', 403);
                }
                app()->instance('extensions.worker', $workerId);
                try {
                    app(ModuleLifecycle::class)->enable(HandlerPolicy::MODULE, 'standard', false);
                } finally {
                    app()->forgetInstance('extensions.worker');
                }
            }
            if (! $this->enabled()) {
                throw new ExtensionException('handler', 403);
            }
        } finally {
            $conn->selectOne("select pg_advisory_unlock(hashtext('extensions.handler'))", [], false);
        }
    }

    public function enabled(): bool
    {
        $module = HandlerPolicy::MODULE;
        $status = app(ModuleLifecycle::class)->status($module);
        $context = app(TenantContextResolver::class)->current();
        if ($status->name !== $module
            || $status->edition !== 'standard'
            || $status->pendingUpgrade
            || $status->codeVersion === ''
            || ! in_array($status->state, [ModuleState::Available, ModuleState::Enabled, ModuleState::Disabled], true)
            || ($status->state !== ModuleState::Available && $status->dbVersion !== $status->codeVersion)
            || ! app(HandlerPolicy::class)->check($context, $module, 'standard')->allowed
            || ! app(ModuleActivationGate::class)->check($context, $module, 'standard')->allowed) {
            throw new ExtensionException('handler', 403);
        }

        return $status->state === ModuleState::Enabled;
    }
}
