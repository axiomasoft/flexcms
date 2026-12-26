<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Packman;

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\ScopePrincipal;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Data\Data\DataScope;
use CoreX\Foundation\Data\ModuleRef;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Installation\SitesActivation;
use FlexCMS\Sites\SitesModule;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;

final class HandlerPolicy implements ModuleActivationGate
{
    public const string MODULE = 'flexcms/block-declarative';

    public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
    {
        if ($module === SitesModule::owner()) {
            return app(SitesActivation::class)->check($ctx, $module, $edition);
        }

        $current = app(TenantContextResolver::class)->current();

        return $module === self::MODULE && $edition === 'standard'
            && in_array(app(ProfileRuntimeContext::class)->profile(), ['cms', 'store'], true)
            && $ctx instanceof TenantContext && $ctx->isBoxed() && ! $ctx->workspace instanceof WorkspaceRef
            && $ctx->id() === $current->id()
            && $ctx->isBoxed() === $current->isBoxed()
            && $ctx->workspace === $current->workspace
            ? ModuleActivationDecision::allow()
            : ModuleActivationDecision::deny('extensions.handler');
    }

    public function inspect(ScopePrincipal $principal, DataScope $scope, ModuleRef $module): bool
    {
        $user = SiteUser::fromGuard();

        return app()->runningInConsole() && app(SiteDataContext::class)->matches($scope)
            && $module->package === self::MODULE && $principal->kind === 'user'
            && $principal->id === $scope->principalId && $user instanceof SiteUser && $user->principalId() === $principal->id;
    }

    public function enable(ScopePrincipal $principal, DataScope $scope, ModuleRef $module): bool
    {
        return app()->runningInConsole() && app()->bound('extensions.worker')
            && $module->package === self::MODULE && $principal->kind === 'user'
            && $principal->id === $scope->principalId && $principal->id === app('extensions.worker');
    }
}
