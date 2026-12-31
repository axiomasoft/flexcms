<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel;

use Flex\Foundation\Context\Contracts\ImpersonationGuard;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantDatabaseLifecycle;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Tenancy\Account\Internal\DatabaseTenantProvisioner;
use Flex\Tenancy\Account\Internal\Lifecycle\AccountLifecycle;
use Flex\Tenancy\Account\Internal\Lifecycle\AccountLifecycleFsm;
use Flex\Tenancy\Account\Internal\PendingPool;
use Flex\Tenancy\Account\Laravel\MigrationWaveOrchestrator;
use Flex\Tenancy\Laravel\Support\AccountLifecyclePolicy;
use Flex\Tenancy\Laravel\Support\HostResolverCacheInvalidator;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Flex\Tenancy\Provisioning\Contracts\AccountResources;
use Flex\Tenancy\Provisioning\Contracts\TemplateIntegrityChecks;
use Flex\Tenancy\Provisioning\Internal\DatabaseTenantLifecycle;
use Flex\Tenancy\Provisioning\Internal\TenancyModuleReferences;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Connectors\ConnectionFactory;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Psr\Clock\ClockInterface;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ProvisioningRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(TenancyModuleReferences::class);
        $app->tag(TenancyModuleReferences::class, ModuleReferences::class);

        $app->singleton(
            DatabaseTenantProvisioner::class,
            static fn (Application $app): DatabaseTenantProvisioner => new DatabaseTenantProvisioner(
                centralConnection: $app->make(TenancyOptions::class)->centralConnection,
                templateIntegrityVerifier: $app->make(TemplateIntegrityChecks::class),
            ),
        );

        $app->singleton(
            PendingPool::class,
            static fn (Application $app): PendingPool => new PendingPool(
                centralConnection: $app->make(TenancyOptions::class)->centralConnection,
                provisioner: $app->make(DatabaseTenantProvisioner::class),
                resources: $app->make(AccountResources::class),
                templateIntegrityVerifier: $app->make(TemplateIntegrityChecks::class),
                connections: $app->make(ConnectionResolverInterface::class),
            ),
        );

        $app->singleton(
            DatabaseTenantLifecycle::class,
            static fn (Application $app): DatabaseTenantLifecycle => new DatabaseTenantLifecycle(
                centralConnection: $app->make(TenancyOptions::class)->centralConnection,
                connections: $app->make(ConnectionResolverInterface::class),
                clock: $app->make(ClockInterface::class),
                events: $app->make(Dispatcher::class),
                resources: $app->make(AccountResources::class),
            ),
        );
        $app->singleton(
            TenantDatabaseLifecycle::class,
            static fn (Application $app): DatabaseTenantLifecycle => $app->make(
                DatabaseTenantLifecycle::class,
            ),
        );

        $app->scoped(
            AccountLifecycle::class,
            static fn (Application $app): AccountLifecycle => new AccountLifecycle(
                centralConnection: $app->make(TenancyOptions::class)->centralConnection,
                pendingPool: $app->make(PendingPool::class),
                fsm: $app->make(AccountLifecycleFsm::class),
                tenantDatabaseLifecycle: $app->make(TenantDatabaseLifecycle::class),
                impersonationGuard: $app->make(ImpersonationGuard::class),
                templateIntegrityVerifier: $app->make(TemplateIntegrityChecks::class),
                lifecycle: $app->make(AccountLifecyclePolicy::class),
                connections: $app->make(ConnectionResolverInterface::class),
                clock: $app->make(ClockInterface::class),
                events: $app->make(Dispatcher::class),
                connectionFactory: $app->make(ConnectionFactory::class),
                hostCache: $app->make(HostResolverCacheInvalidator::class),
            ),
        );

        $app->singleton(
            MigrationWaveOrchestrator::class,
            static fn (Application $app): MigrationWaveOrchestrator => new MigrationWaveOrchestrator(
                centralConnection: $app->make(TenancyOptions::class)->centralConnection,
                tenancy: $app->make(TenancyManager::class),
                templateIntegrityVerifier: $app->make(TemplateIntegrityChecks::class),
                schema: $app->make(SchemaMigrator::class),
            ),
        );
    }
}
