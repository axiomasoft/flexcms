<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Laravel;

use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\CentralWorkRunner;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\ImpersonationGuard;
use Flex\Foundation\Context\Contracts\ImpersonationService;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ProviderEffectRecovery;
use Flex\Foundation\Context\Contracts\ScopeAdmission;
use Flex\Foundation\Context\Contracts\ScopeAuthority;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkPrincipalAuthority;
use Flex\Foundation\Context\Contracts\WorkScopeDirectory;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Exceptions\StaleEpochJobException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ExecutionContextTenantResolver;
use Flex\Foundation\Context\Internal\AuthenticatedWorkPrincipal;
use Flex\Foundation\Context\Internal\BoxedCentralWorkRunner;
use Flex\Foundation\Context\Internal\BoxedWorkScopeDirectory;
use Flex\Foundation\Context\Internal\ImpersonationGuard as ImpersonationGuardImplementation;
use Flex\Foundation\Context\Internal\LocalWorkTransactions;
use Flex\Foundation\Context\Internal\NullTenancyManager;
use Flex\Foundation\Context\Internal\RequiredPhysicalBindingVerifier;
use Flex\Foundation\Context\Internal\StoredWorkOrigins;
use Flex\Foundation\Context\Internal\VerifiedWorkScope;
use Flex\Foundation\Context\Internal\WorkProcessHealth;
use Flex\Foundation\Context\UnboundContext;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Log\Context\Repository as LogContextRepository;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Context;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfiguredImplementation;
use Packman\Foundation\Contracts\PackageRegistrar;
use Tenant\Tenant;

/** Composition of the kernel module; the public provider delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ContextRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->afterResolving('queue', static fn (QueueManager $queues) => $queues->addConnector('sync', static fn (): ScopedSyncConnector => new ScopedSyncConnector));
        $app->make(Dispatcher::class)->listen(JobProcessing::class, static function (JobProcessing $event): void {
            $container = Container::getInstance();
            if ($container->bound(WorkQueueBoundary::class)) {
                $container->make(WorkQueueBoundary::class)->processing($event);
            }
        });
        $app->bind(ImpersonationGuard::class, ImpersonationGuardImplementation::class);
        $app->singleton(ExecutionContextTenantResolver::class, static fn (Application $app): ExecutionContextTenantResolver => new ExecutionContextTenantResolver(
            holder: $app->make(ContextStateHolder::class),
        ));
        $app->afterResolving(ExecutionContextTenantResolver::class, static function (ExecutionContextTenantResolver $resolver, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($resolver);
            }
        });
        $app->singleton(TenantContextResolver::class, static fn (Application $app): TenantContextResolver => ConfiguredImplementation::resolve(app: $app, contract: TenantContextResolver::class, implementation: $app->make(CoreOptions::class)->tenantContextResolver));
        $app->singleton(ScopeOptions::class, static fn (Application $app): ScopeOptions => ScopeOptionsFactory::fromArray(
            (array) $app->make(Repository::class)->get('corex.scope', []),
        ));
        $app->singletonIf(WorkerStateRegistry::class);
        $app->singletonIf(OctaneLifecycleSubscriber::class);
        $app->singleton(ConfiguredInstallation::class, static fn (Application $app): ConfiguredInstallation => ConfiguredInstallation::fromConfig(
            $app->make(Repository::class)->get('flexcms'),
        ));
        // The holder owns the active context; the container instance mirrors it for injection.
        $app->singleton(ContextStateHolder::class, static fn (): ContextStateHolder => new ContextStateHolder(
            static function (ExecutionContext|UnboundContext $context): void {
                $container = Container::getInstance();
                if ($context instanceof ExecutionContext) {
                    $container->instance(ExecutionContext::class, $context);
                } else {
                    $container->forgetInstance(ExecutionContext::class);
                }
            },
        ));
        $app->afterResolving(ContextStateHolder::class, static function (ContextStateHolder $holder, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($holder);
            }
        });
        $app->singleton(ExecutionContextRunner::class, static fn (Application $app): ExecutionContextRunner => new ExecutionContextRunner(
            holder: $app->make(ContextStateHolder::class),
            connections: $app->bound(ConnectionResolverInterface::class) ? $app->make(ConnectionResolverInterface::class) : null,
            tenant: $app->bound(Tenant::class) ? $app->make(Tenant::class) : null,
        ));
        $app->singleton(WorkProcessHealth::class);
        $app->singleton(LocalWorkTransactions::class);
        $app->afterResolving(LocalWorkTransactions::class, static function (LocalWorkTransactions $tx, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($tx);
            }
        });
        $app->singleton(WorkQueueHandlers::class);
        $app->singleton(WorkQueueBoundary::class, static fn (Application $app): WorkQueueBoundary => new WorkQueueBoundary(handlers: $app->make(WorkQueueHandlers::class), application: static fn (): Container => Container::getInstance()));
        $app->afterResolving(WorkQueueBoundary::class, static function (WorkQueueBoundary $boundary, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($boundary);
            }
        });
        $app->bind(CentralWorkRunner::class, BoxedCentralWorkRunner::class);
        $app->scoped(VerifiedWorkScope::class, static fn (): VerifiedWorkScope => new VerifiedWorkScope(static fn (): Container => Container::getInstance()));
        $app->alias(VerifiedWorkScope::class, CurrentWorkScope::class);
        $app->alias(VerifiedWorkScope::class, ProviderEffectRecovery::class);
        $app->alias(VerifiedWorkScope::class, DataScopeFactory::class);
        $app->alias(VerifiedWorkScope::class, WorkScopeRunner::class);
        $app->alias(VerifiedWorkScope::class, StoredWorkRunner::class);
        $app->scoped(StoredWorkIssuer::class, StoredWorkOrigins::class);
        $app->scoped(ScopeAuthority::class, DatabaseScopeControl::class);
        $app->scoped(ScopeAdmission::class, DatabaseScopeControl::class);
        $app->scoped(ProviderEffectLedger::class, DatabaseScopeControl::class);
        $app->scoped(PhysicalBindingVerifier::class, RequiredPhysicalBindingVerifier::class);
        $app->scoped(WorkScopeDirectory::class, BoxedWorkScopeDirectory::class);
        $app->scoped(WorkPrincipalAuthority::class, AuthenticatedWorkPrincipal::class);
        $app->bind(NullTenancyManager::class, static fn (): NullTenancyManager => new NullTenancyManager(
            resolver: static fn (): TenantContextResolver => Container::getInstance()->make(TenantContextResolver::class),
            holder: static fn (): ContextStateHolder => Container::getInstance()->make(ContextStateHolder::class),
            installation: static fn (): ConfiguredInstallation => Container::getInstance()->make(ConfiguredInstallation::class),
        ));
        $app->singleton(TenancyManager::class, static fn (Application $app): TenancyManager => ConfiguredImplementation::resolve(app: $app, contract: TenancyManager::class, implementation: $app->make(CoreOptions::class)->tenancyManager));
        $app->singleton(ImpersonationService::class, static fn (Application $app): ImpersonationService => ConfiguredImplementation::resolve(app: $app, contract: ImpersonationService::class, implementation: $app->make(CoreOptions::class)->impersonationService));
    }

    #[Override]
    public function boot(Application $app): void
    {
        Queue::createPayloadUsing(static function (string $connection, ?string $queue, array $payload): array {
            /** @var array<string, mixed> $payload */
            return self::payloadHook($payload);
        });
        $events = $app->make(Dispatcher::class);

        // Clear ExecutionContext, WorkerStateRegistry, auth/session state, and scoped instances on all Octane boundaries.
        $app->make(OctaneLifecycleSubscriber::class)->subscribe($events);

        if (class_exists(Context::class) && $app->bound(LogContextRepository::class)) {
            Context::dehydrating(static function (LogContextRepository $context): void {
                $container = Container::getInstance();
                if (! $container->bound(ContextStateHolder::class)) {
                    return;
                }
                $holder = $container->make(ContextStateHolder::class);
                $current = $holder->current();
                if ($current instanceof ExecutionContext) {
                    $context->addHidden(ExecutionContextRunner::LARAVEL_CONTEXT_KEY, $current->toScalarProjection());
                } else {
                    $context->forgetHidden(ExecutionContextRunner::LARAVEL_CONTEXT_KEY);
                }
            });
            Context::hydrated(static function (LogContextRepository $context): void {
                $container = Container::getInstance();
                if (! $container->bound(ContextStateHolder::class)) {
                    return;
                }
                $payload = $context->getHidden(ExecutionContextRunner::LARAVEL_CONTEXT_KEY);
                $holder = $container->make(ContextStateHolder::class);
                if (! is_array($payload)) {
                    // A job without a payload must not inherit the context of the job before it.
                    $holder->restore(UnboundContext::instance());

                    return;
                }

                $currentEpoch = $container->bound(ConfiguredInstallation::class)
                    ? $container->make(ConfiguredInstallation::class)->restoreEpoch
                    : ConfiguredInstallation::INITIAL_EPOCH;

                $runner = $container->make(ExecutionContextRunner::class);
                try {
                    $hydrated = $runner->hydrate($payload, $currentEpoch);
                } catch (StaleEpochJobException $e) {
                    $holder->restore(UnboundContext::instance());
                    throw $e;
                }

                $holder->restore($hydrated);
            });
        }
        $events->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
            $container = Container::getInstance();
            if ($container->resolved(LocalWorkTransactions::class)) {
                $container->make(LocalWorkTransactions::class)->query($event);
            }
        });
        $events->listen([TransactionCommitted::class, TransactionRolledBack::class], static function (TransactionCommitted|TransactionRolledBack $event): void {
            $container = Container::getInstance();
            if ($container->resolved(LocalWorkTransactions::class)) {
                $container->make(LocalWorkTransactions::class)->completed($event);
            }
        });

        $events->listen(JobAttempted::class, static function (JobAttempted $event): void {
            $container = Container::getInstance();
            if ($container->bound(WorkQueueBoundary::class)) {
                $container->make(WorkQueueBoundary::class)->finished($event);
            }
        });
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed> */
    private static function payloadHook(array $payload): array
    {
        $container = Container::getInstance();

        if (! $container->bound(WorkQueueBoundary::class) || ($payload['job'] ?? null) === WorkQueueHandler::class.'@fire') {
            return [];
        }

        return $container->make(WorkQueueBoundary::class)->stamp($payload);
    }
}
