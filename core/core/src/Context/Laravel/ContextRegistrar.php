<?php

declare(strict_types=1);

namespace CoreX\Context\Laravel;

use CoreX\Config\Data\CoreOptions;
use CoreX\Context\ContextStateHolder;
use CoreX\Context\Contracts\CentralWorkRunner;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\ImpersonationGuard;
use CoreX\Context\Contracts\ImpersonationService;
use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\ProviderEffectLedger;
use CoreX\Context\Contracts\ProviderEffectRecovery;
use CoreX\Context\Contracts\ScopeAdmission;
use CoreX\Context\Contracts\ScopeAuthority;
use CoreX\Context\Contracts\StoredWorkIssuer;
use CoreX\Context\Contracts\StoredWorkRunner;
use CoreX\Context\Contracts\TenancyManager;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Contracts\WorkScopeDirectory;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Context\ExecutionContext;
use CoreX\Context\ExecutionContextRunner;
use CoreX\Context\Internal\AuthenticatedWorkPrincipal;
use CoreX\Context\Internal\BoxedCentralWorkRunner;
use CoreX\Context\Internal\BoxedWorkScopeDirectory;
use CoreX\Context\Internal\ImpersonationGuard as ImpersonationGuardImplementation;
use CoreX\Context\Internal\LocalWorkTransactions;
use CoreX\Context\Internal\NullTenancyManager;
use CoreX\Context\Internal\RequiredPhysicalBindingVerifier;
use CoreX\Context\Internal\StoredWorkOrigins;
use CoreX\Context\Internal\VerifiedWorkScope;
use CoreX\Context\Internal\WorkProcessHealth;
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
        $app->make(Dispatcher::class)->listen(JobProcessing::class, [WorkQueueBoundary::class, 'processing']);
        $app->bind(ImpersonationGuard::class, ImpersonationGuardImplementation::class);
        $app->singleton(TenantContextResolver::class, static fn (Application $app): TenantContextResolver => ConfiguredImplementation::resolve(app: $app, contract: TenantContextResolver::class, implementation: $app->make(CoreOptions::class)->tenantContextResolver));
        $app->singleton(ScopeOptions::class, static fn (Application $app): ScopeOptions => ScopeOptionsFactory::fromArray(
            (array) $app->make(Repository::class)->get('corex.scope', []),
        ));
        $app->singleton(ContextStateHolder::class);
        $app->singleton(ExecutionContextRunner::class, static fn (Application $app): ExecutionContextRunner => new ExecutionContextRunner(
            holder: $app->make(ContextStateHolder::class),
            connections: $app->bound(ConnectionResolverInterface::class) ? $app->make(ConnectionResolverInterface::class) : null,
            tenant: $app->bound(Tenant::class) ? $app->make(Tenant::class) : null,
        ));
        $app->singleton(WorkProcessHealth::class);
        $app->singleton(LocalWorkTransactions::class);
        $app->singleton(WorkQueueHandlers::class);
        $app->singleton(WorkQueueBoundary::class, static fn (Application $app): WorkQueueBoundary => new WorkQueueBoundary(handlers: $app->make(WorkQueueHandlers::class), application: static fn (): Container => Container::getInstance()));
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
        $app->bind(NullTenancyManager::class, static fn (): NullTenancyManager => new NullTenancyManager(static fn (): TenantContextResolver => Container::getInstance()->make(TenantContextResolver::class)));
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

        // Clear ExecutionContext, principal state, and DB modification flags on all Octane lifecycle boundaries.
        $worker = $app->make(Container::class);
        $runner = $app->make(ExecutionContextRunner::class);
        $flush = static function () use ($worker, $runner): void {
            $runner->resetForOctane();
            $worker->forgetScopedInstances();
        };
        foreach ([
            'Laravel\\Octane\\Events\\RequestReceived',
            'Laravel\\Octane\\Events\\RequestTerminated',
            'Laravel\\Octane\\Events\\WorkerErrorOccurred',
            'Laravel\\Octane\\Events\\OperationTerminated',
        ] as $octaneEvent) {
            $events->listen($octaneEvent, $flush);
        }

        if (class_exists(Context::class) && $app->bound(LogContextRepository::class)) {
            Context::dehydrating(static function (LogContextRepository $context) use ($app): void {
                $holder = $app->make(ContextStateHolder::class);
                $current = $holder->current();
                if ($current instanceof ExecutionContext) {
                    $context->addHidden(ExecutionContextRunner::LARAVEL_CONTEXT_KEY, $current->toScalarProjection());
                }
            });
            Context::hydrated(static function (LogContextRepository $context) use ($app): void {
                $payload = $context->getHidden(ExecutionContextRunner::LARAVEL_CONTEXT_KEY);
                if (is_array($payload)) {
                    $app->make(ContextStateHolder::class)->bind(ExecutionContext::fromScalarProjection($payload));
                }
            });
        }
        $events->listen(QueryExecuted::class, [LocalWorkTransactions::class, 'query']);
        $events->listen([TransactionCommitted::class, TransactionRolledBack::class], [LocalWorkTransactions::class, 'completed']);

        $events->listen(JobAttempted::class, [WorkQueueBoundary::class, 'finished']);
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
