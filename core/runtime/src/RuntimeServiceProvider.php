<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use FlexCMS\Runtime\Bootstrap\OperationRuntimeBindings;
use FlexCMS\Runtime\Bootstrap\RuntimePlatformBindings;
use FlexCMS\Runtime\Console\CompileTopologyCommand;
use FlexCMS\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexCMS\Runtime\Topology\TopologyCompiler;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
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
        $app = $this->app;
        $markScheduler = static function () use ($app): void {
            try {
                $app->make(ConnectionHygiene::class)->assertIdle();
                $app->make(ProgressHeartbeat::class)->mark('scheduler');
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
