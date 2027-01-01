<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel;

use Flex\Foundation\Context\Contracts\CentralWorkRunner;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkPrincipalAuthority;
use Flex\Foundation\Context\Contracts\WorkScopeDirectory;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Context\Laravel\WorkQueueHandlers;
use Flex\Foundation\Storage\Contracts\TenantStorage;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Tenancy\Account\Internal\Jobs\CreateDatabaseFromTemplate;
use Flex\Tenancy\Identity\Internal\Jobs\SyncIdentityToAccount;
use Flex\Tenancy\Impersonation\Internal\ImpersonatedModelWriteGuard;
use Flex\Tenancy\Internal\DangerousModesCheck;
use Flex\Tenancy\Laravel\Support\AccountLifecyclePolicy;
use Flex\Tenancy\Laravel\Support\ImpersonationPolicy;
use Flex\Tenancy\Laravel\Support\StatusGatePolicy;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Flex\Tenancy\Runtime\Internal\CloudCentralWorkRunner;
use Flex\Tenancy\Runtime\Internal\Storage\ContextTenantStorage;
use Flex\Tenancy\Runtime\Internal\TenancyManagerContextResolver;
use Flex\Tenancy\Runtime\Internal\TenantPhysicalBindingVerifier;
use Flex\Tenancy\Runtime\Internal\TenantRuntimeManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\RuntimeConfigCheck;
use Packman\Foundation\Contracts\PackageRegistrar;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class RuntimeRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $options = $app->make(TenancyOptions::class);
        $app->instance(ImpersonationPolicy::class, $options->impersonation);
        $app->scoped(ImpersonatedModelWriteGuard::class);
        $app->tag([DangerousModesCheck::class], RuntimeConfigCheck::class);
        $app->instance(AccountLifecyclePolicy::class, $options->lifecycle);
        $app->instance(StatusGatePolicy::class, $options->statusGate);

        $app->singleton(TenantRuntimeManager::class);
        $app->afterResolving(TenantRuntimeManager::class, static function (TenantRuntimeManager $manager, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($manager);
            }
        });
        $app->singleton(TenancyManager::class, static fn (Application $app): TenantRuntimeManager => $app->make(TenantRuntimeManager::class));
        $app->scoped(WorkPrincipalAuthority::class, MembershipWorkPrincipal::class);
        $app->bind(CentralWorkRunner::class, static fn (Application $app): CentralWorkRunner => new CloudCentralWorkRunner(
            runtime: $app->make(TenantRuntime::class), app: $app->make(Container::class), auth: $app->make(WorkAuthentication::class),
            profile: new ProfileRef($app->make(Repository::class)->string('tenant.runtime_profile'), 1),
        ));
        $app->afterResolving(WorkQueueHandlers::class, self::declareCentralJobs(...));
        $app->singleton(TenantContextResolver::class, TenancyManagerContextResolver::class);
        $app->scoped(PhysicalBindingVerifier::class, TenantPhysicalBindingVerifier::class);
        $app->scoped(WorkScopeDirectory::class, CloudWorkScopeDirectory::class);

        $app->scoped(
            TenantStorage::class,
            static fn (Application $app): ContextTenantStorage => new ContextTenantStorage(
                contexts: $app->make(TenantContextResolver::class),
                filesystems: new FilesystemManager($app),
                durableDriver: $options->storageDurableDriver,
                durableRoot: $options->storageDurableRoot,
                ephemeralRoot: $options->storageEphemeralRoot,
            ),
        );

    }

    private static function declareCentralJobs(WorkQueueHandlers $handlers): void
    {
        $handlers->central(CreateDatabaseFromTemplate::class);
        $handlers->tenant(SyncIdentityToAccount::class);
    }

    #[Override]
    public function boot(Application $app): void {}
}
