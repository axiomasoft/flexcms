<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Packman;

use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Extensions\ClaimRequest;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Enums\Lifecycle\ModuleState;

final class EnsureHandler
{
    public function handle(\stdClass $claim): void
    {
        // CoreX owns its lifecycle transaction. Serialize status/enable across that boundary.
        $db = DB::connection();
        $renewAt = microtime(true) + 20;
        while (! (bool) ($db->selectOne("select pg_try_advisory_lock(hashtext('extensions.handler')) as acquired", [], false)->acquired ?? false)) {
            usleep(100000);
            if (microtime(true) >= $renewAt) {
                app(ClaimRequest::class)->renew($claim);
                $renewAt = microtime(true) + 20;
            }
        }
        try {
            app(ClaimRequest::class)->renew($claim);
            if (! $this->enabled()) {
                $user = SiteUser::fromGuard();
                if (! $user instanceof SiteUser) {
                    throw new Denied('handler');
                }
                app()->instance('extensions.worker', $user->principalId());
                try {
                    app(ModuleLifecycle::class)->enable(HandlerPolicy::MODULE, 'standard', false);
                } finally {
                    app()->forgetInstance('extensions.worker');
                }
            }
            if (! $this->enabled()) {
                throw new Denied('handler');
            }
        } finally {
            $db->selectOne("select pg_advisory_unlock(hashtext('extensions.handler'))", [], false);
        }
    }

    public function enabled(): bool
    {
        $module = HandlerPolicy::MODULE;
        $status = app(ModuleLifecycle::class)->status($module);
        $context = app(TenantContextResolver::class)->current();
        if ($status->name !== $module || $status->edition !== 'standard' || $status->pendingUpgrade
            || $status->codeVersion === '' || ! in_array($status->state, [ModuleState::Available, ModuleState::Enabled, ModuleState::Disabled], true)
            || ($status->state !== ModuleState::Available && $status->dbVersion !== $status->codeVersion)
            || ! app(HandlerPolicy::class)->check($context, $module, 'standard')->allowed
            || ! app(ModuleActivationGate::class)->check($context, $module, 'standard')->allowed) {
            throw new Denied('handler');
        }

        return $status->state === ModuleState::Enabled;
    }
}
