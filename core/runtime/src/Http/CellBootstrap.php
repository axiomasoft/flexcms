<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Http;

use Closure;
use FlexCMS\Runtime\ConnectionHygiene;
use FlexCMS\Runtime\Database\DatabaseConfigFactory;
use FlexCMS\Runtime\Service;
use FlexCMS\Testing\LaravelDestructiveGuard;
use FlexCMS\Testing\TestEnvironment;
use FlexCMS\Testing\TestGuardConfig;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Laravel\Http\ContextRequestBoundary;

/**
 * Single assembly point of every macro-cell (`apps/<cell>/bootstrap/app.php` <= 20 LOC).
 *
 * create() layers on top of Service::configure():
 * - ProblemExceptionHandler as the catch-all RFC 9457 renderer (ADR-N04);
 * - RuntimeServiceProvider (via Service) + host config overrides + canonical DB connections;
 * - global scheduler policy `Schedule::alwaysOnOneServer()` with `useCache(<lock store>)` (ADR-N36);
 * - the outermost synchronous HTTP boundary: this class as middleware (`$next($request)` inside
 *   `try { ... } finally { ConnectionHygiene::resetAll() }`) wrapping ContextRequestBoundaryMiddleware.
 */
final readonly class CellBootstrap
{
    public function __construct(private ConnectionHygiene $hygiene) {}

    #[\NoDiscard]
    public static function create(CellBootstrapConfig $config): Application
    {
        $projectorConfig = new ProblemProjectorConfig($config->errorUrnPrefix, $config->emitLegacyV1Code);

        $builder = Service::configure($config->basePath, $config->cellId);
        $builder->withExceptions(static function (Exceptions $exceptions): void {
            ProblemExceptionHandler::register(
                $exceptions,
                static fn (): ProblemExceptionHandler => app(ProblemExceptionHandler::class),
            );
        });
        $app = $builder->create();

        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($config, $projectorConfig): void {
            $repository = $app->make(Repository::class);
            $repository->set([
                'runtime.problem_type_prefix' => $projectorConfig->errorUrnPrefix,
                'runtime.problem_emit_legacy_v1' => $projectorConfig->emitLegacyV1Code,
                'runtime.scheduler_lock_store' => $config->schedulerLockStore,
            ]);
            if (! $repository->has('cache.stores.'.$config->schedulerLockStore)) {
                $repository->set('cache.stores.'.$config->schedulerLockStore, [
                    'driver' => 'redis',
                    'connection' => 'default',
                    'lock_connection' => 'default',
                ]);
            }
            foreach ($config->configOverrides as $key => $value) {
                $repository->set((string) $key, $value);
            }
            if ($config->registerDatabaseConnections) {
                self::registerDatabaseConnections($repository, $config->cellId);
            }
        });

        self::registerScheduler($app, $config->schedulerLockStore);
        $app->booted(static function (Application $app): void {
            self::registerHttpBoundary($app);
        });

        if ($config->testGuardPrefix !== null) {
            self::registerTestGuard($app, $config->testGuardPrefix);
        }
        foreach ($config->configurators as $configurator) {
            if ($configurator instanceof Closure) {
                $configurator($app);
            }
        }

        return $app;
    }

    /**
     * Outermost synchronous request boundary: the real Response flows back to outer layers and
     * every pooled PDO handle is reset (`DISCARD ALL` + pinned search_path) once the request ends.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } finally {
            $this->hygiene->resetAll();
        }
    }

    private static function registerScheduler(Application $app, string $lockStore): void
    {
        Schedule::alwaysOnOneServer();
        $apply = static function (Schedule $schedule) use ($lockStore): void {
            $schedule->useCache($lockStore);
        };
        $app->afterResolving(Schedule::class, $apply);
        if ($app->resolved(Schedule::class)) {
            $apply($app->make(Schedule::class));
        }
    }

    private static function registerHttpBoundary(Application $app): void
    {
        $app->bindIf(ContextRequestBoundaryMiddleware::class, static function (Application $app): ContextRequestBoundaryMiddleware {
            $prefix = $app->make(Repository::class)->get('runtime.problem_type_prefix');

            return new ContextRequestBoundaryMiddleware(
                $app->make(ContextRequestBoundary::class),
                is_string($prefix) && $prefix !== '' ? $prefix : 'urn:chassis:error:',
            );
        });

        $install = static function (mixed $kernel) use ($app): void {
            if (! $kernel instanceof HttpKernel) {
                return;
            }
            if (! $app->bound(ContextRequestBoundary::class)) {
                throw new RuntimeException(
                    'ContextRequestBoundary must be bound before booting the HTTP kernel.',
                );
            }
            $kernel->prependMiddleware(ContextRequestBoundaryMiddleware::class);
            // Prepended last => outermost: hygiene runs after the tenant frame has been released.
            $kernel->prependMiddleware(self::class);
        };

        if ($app->resolved(HttpKernelContract::class)) {
            $install($app->make(HttpKernelContract::class));

            return;
        }
        $app->afterResolving(HttpKernelContract::class, $install);
    }

    private static function registerDatabaseConnections(Repository $repository, string $cellId): void
    {
        $searchPath = $repository->get('database.connections.pgsql.search_path');
        if (! is_string($searchPath) || $searchPath === '') {
            return;
        }

        $env = [];
        foreach (DatabaseConfigFactory::ENV_KEYS as $key) {
            $value = Env::get($key);
            if (is_string($value) || is_int($value)) {
                $env[$key] = $value;
            }
        }

        foreach (DatabaseConfigFactory::make(str_replace('-', '_', $cellId), $searchPath, $env) as $name => $connection) {
            if (! $repository->has('database.connections.'.$name)) {
                $repository->set('database.connections.'.$name, $connection);
            }
        }
    }

    private static function registerTestGuard(Application $app, string $prefix): void
    {
        if (! class_exists(TestGuardConfig::class) || ! class_exists(LaravelDestructiveGuard::class)
            || ! class_exists(TestEnvironment::class)) {
            throw new RuntimeException('The destructive test guard is required but not installed.');
        }

        $guardConfig = TestGuardConfig::forPrefix($prefix);
        $guard = new LaravelDestructiveGuard($guardConfig);
        $app->instance(TestGuardConfig::class, $guardConfig);
        $app->instance(LaravelDestructiveGuard::class, $guard);
        TestEnvironment::configure($app, $guardConfig);
        $guard->register($app);
    }
}
