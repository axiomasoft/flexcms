<?php

declare(strict_types=1);

namespace Tenant\Laravel\Registrars;

use Illuminate\Cache\CacheManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Queue\Worker;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Tenant\Contracts\Context\ContextCodec;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Internal\Configuration\BindingGuard;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Console\ConsoleCommandProbe;
use Tenant\Laravel\Internal\Queue\ControlQueueManager;
use Tenant\Laravel\Internal\Queue\LaravelContextDispatcher;
use Tenant\Laravel\Internal\Queue\QueueConfiguration;
use Tenant\Laravel\Internal\Queue\QueueContextBoundary;
use Tenant\Laravel\Internal\Queue\QueueEventRegistrar;
use Tenant\Laravel\Queue\ContextDispatcher;
use Tenant\Laravel\Queue\QueueRegistry;

/**
 * Registers Tenant signed queue dispatch, central control cache wiring, and job context boundaries.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class TenantQueueRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->extend('queue', static function (mixed $original, Container $container) use ($app): mixed {
            if (! $container->bound(QueueRegistry::class)) {
                return $original;
            }

            $manager = new ControlQueueManager($app, self::controlCache($container));
            new QueueServiceProvider($app)->registerConnectors($manager);
            if ($original instanceof QueueManager) {
                $manager->copyConnectorsFrom($original);
            }

            return $manager;
        });

        $app->afterResolving('queue.worker', static function (mixed $worker) use ($app): void {
            if ($app->bound(QueueRegistry::class) && $worker instanceof Worker) {
                $worker->setCache(self::controlCache($app));
            }
        });

        $app->extend(RestartCommand::class, static function (mixed $command, Container $container): mixed {
            if (! $container->bound(QueueRegistry::class)) {
                return $command;
            }

            return new RestartCommand(self::controlCache($container));
        });

        $app->singletonIf(ContextDispatcher::class, static fn (Container $app): LaravelContextDispatcher => new LaravelContextDispatcher(
            FrameworkConfig::service($app, TenantRuntime::class, TenantRuntime::class),
            FrameworkConfig::service($app, ContextCodec::class, ContextCodec::class),
            FrameworkConfig::service($app, QueueRegistry::class, QueueRegistry::class),
            FrameworkConfig::service($app, 'queue', QueueManager::class),
        ));

        $app->singleton(QueueContextBoundary::class);
    }

    #[Override]
    public function boot(Application $app): void
    {
        if (ConsoleCommandProbe::isDiagnosticCommand($app)) {
            return;
        }

        if (! $app->bound(QueueRegistry::class)) {
            return;
        }

        $registry = FrameworkConfig::service($app, QueueRegistry::class, QueueRegistry::class);
        BindingGuard::freeze($app, QueueRegistry::class, $registry);

        $options = FrameworkConfig::service($app, TenantOptions::class, TenantOptions::class);
        $queueConfig = FrameworkConfig::service($app, 'config', Repository::class);

        if (QueueConfiguration::mismatches($queueConfig, $options->centralConnection) !== []) {
            throw new TenantFailure('facility_configuration');
        }

        new QueueEventRegistrar(
            FrameworkConfig::service($app, QueueContextBoundary::class, QueueContextBoundary::class),
        )->boot(FrameworkConfig::service($app, 'events', Dispatcher::class));
    }

    private static function controlCache(ContainerContract $container): CacheRepository
    {
        $options = FrameworkConfig::service($container, TenantOptions::class, TenantOptions::class);
        $names = $options->centralCacheStores;

        if ($options->queueControlStore !== null) {
            if ($options->queueControlStore === '' || ! in_array($options->queueControlStore, $names, true)) {
                throw new TenantFailure('facility_configuration');
            }

            return FrameworkConfig::service($container, 'cache', CacheManager::class)->store($options->queueControlStore);
        }

        $store = $names[0] ?? null;

        // Checked before the cache manager resolves a store. TenantOptions itself allows a longer list.
        if (count($names) !== 1 || ! is_string($store) || $store === '') {
            throw new TenantFailure('facility_configuration');
        }

        return FrameworkConfig::service($container, 'cache', CacheManager::class)->store($store);
    }
}
