<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use CoreX\Context\Data\ScopePrincipal;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Data\Data\DataScope;
use CoreX\Foundation\Data\ModuleRef;
use FlexCMS\Sites\SitesModule;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;

final class SitesActivation implements ModuleActivationGate
{
    public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
    {
        return $ctx instanceof TenantContext && $ctx->isBoxed() && ! $ctx->workspace instanceof WorkspaceRef
            && $module === SitesModule::owner() && $edition === 'standard'
            ? ModuleActivationDecision::allow() : ModuleActivationDecision::deny('sites.activation');
    }

    public function enable(ScopePrincipal $principal, DataScope $scope, ModuleRef $module): bool
    {
        return app()->bound(VerifiedInstall::class) && app()->runningInConsole() && $module->package === SitesModule::owner()
            && $principal->kind === 'user' && $scope->principalId === $principal->id
            && getenv('SITES_INSTALLER_ID') === $principal->id;
    }
}
