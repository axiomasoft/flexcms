<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Runtime\Data\CellDatabaseOptions;
use Flex\Runtime\Data\CellManifest;
use Flex\Runtime\Database\DatabaseConfigFactory;
use Flex\Runtime\Http\ReadyController;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use RuntimeException;

final class Service
{
    public static function configure(string $basePath, string $serviceId, ?CellDatabaseOptions $database = null): ApplicationBuilder
    {
        $manifest = CellManifest::load($basePath, $serviceId);
        $namespace = str_replace('-', '_', $serviceId);

        $builder = Application::configure(basePath: $basePath)
            ->withEvents(discover: false)
            ->withExceptions()
            ->withProviders([RuntimeServiceProvider::class])
            ->withCommands([ProgressCheckCommand::class])
            ->withRouting(
                web: $basePath.'/routes/web.php',
                api: $basePath.'/routes/api.php',
                commands: $basePath.'/routes/console.php',
                health: '/up',
                then: static function (): void {
                    Route::get('/ready', ReadyController::class);
                },
            )
            ->withMiddleware(static function (Middleware $middleware): void {
                // Local proxy policy is pinned even when an inherited environment requests wider trust.
                $middleware->trustProxies(at: ['127.0.0.0/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
            });

        $app = $builder->create();
        $app->instance(CellManifest::class, $manifest);
        $app->afterBootstrapping(LoadConfiguration::class,
            static function (Application $app) use ($namespace, $manifest, $database): void {
                $config = $app->make(Repository::class);
                $default = $config->string('database.default');
                $connections = $config->array('database.connections');
                if ($database !== null) {
                    $routes = DatabaseConfigFactory::make($namespace, $manifest->searchPath, $database);
                    $connections = ['pgsql' => $routes['tenant']] + $routes + $connections;
                }

                $connection = $connections[$default] ?? null;
                if (! is_array($connection) || ($connection['driver'] ?? null) !== 'pgsql') {
                    throw new RuntimeException('A PostgreSQL connection is required.');
                }
                $connections[$default]['search_path'] = implode(',', $manifest->searchPath->schemas);
                if ($manifest->plane === 'central') {
                    $connections['central'] ??= $connections[$default];
                }

                foreach ($connections as $name => $route) {
                    if (is_array($route) && ($route['driver'] ?? null) === 'pgsql') {
                        $connections[$name]['options'] = DatabaseConfigFactory::pdoOptions($route['options'] ?? []);
                    }
                }

                $config->set([
                    'runtime.service_id' => $manifest->id,
                    'runtime.queue_names' => $manifest->queues,
                    'runtime.readiness_connection' => $default,
                    'database.connections' => $connections,
                    'cache.serializable_classes' => false,
                    'cache.prefix' => $namespace.'_cache_',
                    'cache.stores.'.$namespace.'_session' => ['driver' => 'redis', 'connection' => 'session', 'prefix' => 'sess:'],
                    'database.redis.options.prefix' => $namespace.'_',
                    'database.redis.default.database' => 0,
                    'database.redis.cache.database' => 0,
                    'database.redis.central.database' => 1,
                    'database.redis.session.database' => 2,
                    'session.driver' => 'redis',
                    'session.connection' => 'session',
                    'session.store' => $namespace.'_session',
                    'queue.connections.database.queue' => $manifest->queues[0],
                ]);
            });

        return $builder;
    }
}
