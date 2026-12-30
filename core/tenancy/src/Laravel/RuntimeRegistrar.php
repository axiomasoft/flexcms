<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel;

use FlexCMS\Foundation\Context\Contracts\CentralWorkRunner;
use FlexCMS\Foundation\Context\Contracts\PhysicalBindingVerifier;
use FlexCMS\Foundation\Context\Contracts\TenancyManager;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Contracts\WorkPrincipalAuthority;
use FlexCMS\Foundation\Context\Contracts\WorkScopeDirectory;
use FlexCMS\Foundation\Context\Laravel\WorkAuthentication;
use FlexCMS\Foundation\Context\Laravel\WorkQueueHandlers;
use FlexCMS\Foundation\Storage\Contracts\TenantStorage;
use FlexCMS\Tenancy\Account\Internal\Jobs\CreateDatabaseFromTemplate;
use FlexCMS\Tenancy\Identity\Internal\Jobs\SyncIdentityToAccount;
use FlexCMS\Tenancy\Impersonation\Internal\ImpersonatedModelWriteGuard;
use FlexCMS\Tenancy\Internal\DangerousModesCheck;
use FlexCMS\Tenancy\Laravel\Support\AccountLifecyclePolicy;
use FlexCMS\Tenancy\Laravel\Support\ImpersonationPolicy;
use FlexCMS\Tenancy\Laravel\Support\StatusGatePolicy;
use FlexCMS\Tenancy\Laravel\Support\TenancyOptions;
use FlexCMS\Tenancy\Runtime\Internal\CloudCentralWorkRunner;
use FlexCMS\Tenancy\Runtime\Internal\Storage\ContextTenantStorage;
use FlexCMS\Tenancy\Runtime\Internal\TenancyManagerContextResolver;
use FlexCMS\Tenancy\Runtime\Internal\TenantPhysicalBindingVerifier;
use FlexCMS\Tenancy\Runtime\Internal\TenantRuntimeManager;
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
        // Lazy singleton, never instance(): materializing TenancyOptions here would
        // validate OIDC before Testbench fills it; the provider resolves it in boot().
        $app->singleton(
            TenancyOptions::class,
            static fn (Application $app): TenancyOptions => TenancyOptions::fromArray(
                config: self::configSection(app: $app, key: 'corex-tenancy'),
            ),
        );
        $app->bind(
            ImpersonationPolicy::class,
            static fn (Application $app): ImpersonationPolicy => $app->make(TenancyOptions::class)->impersonation,
        );
        $app->scoped(ImpersonatedModelWriteGuard::class);
        $app->tag([DangerousModesCheck::class], RuntimeConfigCheck::class);
        $app->bind(
            AccountLifecyclePolicy::class,
            static fn (Application $app): AccountLifecyclePolicy => $app->make(TenancyOptions::class)->lifecycle,
        );
        $app->bind(
            StatusGatePolicy::class,
            static fn (Application $app): StatusGatePolicy => $app->make(TenancyOptions::class)->statusGate,
        );

        $app->singleton(TenantRuntimeManager::class);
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
                durableDriver: $app->make(TenancyOptions::class)->storageDurableDriver,
                durableRoot: $app->make(TenancyOptions::class)->storageDurableRoot,
                ephemeralRoot: $app->make(TenancyOptions::class)->storageEphemeralRoot,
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

    /** @return array<string, mixed> */
    private static function configSection(Application $app, string $key): array
    {
        $section = $app->make(Repository::class)->get($key, []);

        if (! is_array($section)) {
            return [];
        }

        return array_filter($section, is_string(...), ARRAY_FILTER_USE_KEY);
    }
}
