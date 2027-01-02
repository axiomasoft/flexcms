<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Outbox\DirtySet\RuntimePoisonedException;
use Flex\Runtime\Bootstrap\OperationRuntimeBindings;
use Flex\Runtime\Bootstrap\RuntimePlatformBindings;
use Flex\Runtime\Http\ContextRequestBoundaryMiddleware;
use Flex\Runtime\Worker\WorkerLifecycleManager;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class RuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        RuntimePlatformBindings::register($this->app);
        OperationRuntimeBindings::register($this->app);
        $this->app->singletonIf(WorkerStateRegistry::class);
        $this->app->singletonIf(WorkerLifecycleManager::class);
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

    public function boot(Dispatcher $events): void
    {
        $options = $this->app->make(RuntimeOptions::class);
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler) use ($options): void {
            ContextRequestBoundaryMiddleware::registerExceptionRenderer($handler, $options->problemTypePrefix);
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
