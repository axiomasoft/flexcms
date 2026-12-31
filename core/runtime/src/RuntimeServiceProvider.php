<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Outbox\DirtySet\RuntimePoisonedException;
use Flex\Runtime\Bootstrap\OperationRuntimeBindings;
use Flex\Runtime\Bootstrap\RuntimePlatformBindings;
use Flex\Runtime\Console\CompileTopologyCommand;
use Flex\Runtime\Fpm\FpmChildHygieneGuard;
use Flex\Runtime\Http\ContextRequestBoundaryMiddleware;
use Flex\Runtime\Topology\TopologyCompiler;
use Flex\Runtime\Worker\WorkerLifecycleManager;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class RuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        RuntimePlatformBindings::register($this->app);
        OperationRuntimeBindings::register($this->app);
        $this->app->singleton(TopologyCompiler::class);
        $this->app->singletonIf(WorkerStateRegistry::class);
        $this->app->singletonIf(
            WorkerLifecycleManager::class,
            static fn (Application $app): WorkerLifecycleManager => new WorkerLifecycleManager(
                stateRegistry: $app->make(WorkerStateRegistry::class),
                connectionHygiene: $app->bound(ConnectionHygiene::class) ? $app->make(ConnectionHygiene::class) : null,
                hygieneGuard: $app->bound(FpmChildHygieneGuard::class) ? $app->make(FpmChildHygieneGuard::class) : null,
            ),
        );
        $this->app->afterResolving(StateMachineSqlGuard::class, static function (StateMachineSqlGuard $guard, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($guard);
            }
        });
        $this->app->afterResolving(TenantSqlGuard::class, static function (TenantSqlGuard $guard, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($guard);
            }
        });

        if (class_exists(SchemaExtensions::class)) {
            SchemaExtensions::registerProviders($this->app, RuntimeSchemaSets::class);
        }
    }

    public function boot(TenantQueueRegistrar $queues, SqlGuardChain $sql, Dispatcher $events, DatabaseManager $db): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CompileTopologyCommand::class]);
        }

        $topology = $this->app->bound('config')
            ? $this->app->make(ConfigRepository::class)->get('runtime.topology', 'classic')
            : 'classic';
        if ($topology === 'distributed') {
            $queues->register();
            $events->listen(ConnectionEstablished::class, static fn (ConnectionEstablished $e) => $sql->attach($e->connection));
            foreach ($db->getConnections() as $connection) {
                $sql->attach($connection);
            }
        }
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            $prefix = $this->app->bound('config')
                ? $this->app->make(ConfigRepository::class)->get('runtime.problem_type_prefix', 'urn:app:error:')
                : 'urn:app:error:';
            ContextRequestBoundaryMiddleware::registerExceptionRenderer(
                $handler,
                is_string($prefix) && $prefix !== '' ? $prefix : 'urn:app:error:',
            );
        });
        $markScheduler = static function (): void {
            try {
                $container = Container::getInstance();
                $container->make(ConnectionHygiene::class)->assertIdle();
                $container->make(ProgressHeartbeat::class)->mark('scheduler');
            } catch (RuntimePoisonedException $failure) {
                self::abortPoisoned($failure);
            }
        };
        $events->listen(ScheduledTaskFinished::class, $markScheduler);
        $events->listen(CommandStarting::class, static function (CommandStarting $event) use ($markScheduler): void {
            if ($event->command === 'schedule:run') {
                $markScheduler();
            }
        });
    }

    public static function abortPoisoned(RuntimePoisonedException $failure): never
    {
        error_log($failure->getMessage());
        exit(ConnectionHygiene::POISON_EXIT);
    }
}
