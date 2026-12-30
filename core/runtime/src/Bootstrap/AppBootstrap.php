<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Bootstrap;

use Closure;
use FlexCMS\Runtime\Apps\AppDescriptor;
use FlexCMS\Runtime\ConnectionHygiene;
use FlexCMS\Runtime\Database\DatabaseConfigFactory;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexCMS\Runtime\Http\ProblemExceptionHandler;
use FlexCMS\Runtime\Http\ProblemProjectorConfig;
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
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Laravel\Http\ContextRequestBoundary;

/**
 * Generalized runtime bootstrapper for Classic, ModularBox, and Distributed topologies (K07).
 */
final readonly class AppBootstrap
{
    public function __construct(private ConnectionHygiene $hygiene) {}

    /**
     * @return array{
     *     topology: string,
     *     pmMaxRequests: int,
     *     octaneAllowed: bool,
     *     strictBackendAffinity: bool,
     *     schedulerLockStore: string,
     *     contextRequestBoundary: string,
     *     problemRoutes: string,
     * }
     */
    public static function policyFor(RuntimeTopology $topology): array
    {
        return [
            'topology' => $topology->value,
            'pmMaxRequests' => $topology->defaultPmMaxRequests(),
            'octaneAllowed' => $topology->allowsOctane(),
            'strictBackendAffinity' => $topology->defaultStrictBackendAffinity(),
            'schedulerLockStore' => $topology->defaultSchedulerLockStore(),
            'contextRequestBoundary' => match ($topology) {
                RuntimeTopology::Classic => 'conditional',
                RuntimeTopology::ModularBox => 'enabled',
                RuntimeTopology::Distributed => 'required',
            },
            'problemRoutes' => $topology->rendersAllRoutesAsProblem() ? 'all' : 'api_wire_only',
        ];
    }

    /**
     * Rejects colliding app identifiers (`a-b` vs `a_b`) while preserving each exact app/cell ID.
     *
     * @param  list<string>  $appIds
     */
    public static function assertNoAppIdCollision(array $appIds): void
    {
        AppDescriptor::assertNoWirePrefixCollision($appIds);
    }

    #[\NoDiscard]
    public static function create(AppBootstrapConfig $config): Application
    {
        $projectorConfig = new ProblemProjectorConfig($config->errorUrnPrefix, $config->emitLegacyV1Code);
        $cellId = str_replace('_', '-', $config->appId);

        $builder = Service::configure($config->basePath, $cellId);
        $topology = $config->topology;
        $builder->withExceptions(static function (Exceptions $exceptions) use ($topology): void {
            ProblemExceptionHandler::register(
                $exceptions,
                static fn (): ProblemExceptionHandler => app(ProblemExceptionHandler::class),
                $topology,
            );
        });
        $app = $builder->create();

        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($config, $projectorConfig): void {
            $repository = $app->make(Repository::class);
            $repository->set([
                'runtime.app_id' => $config->appId,
                'runtime.topology' => $config->topology->value,
                'runtime.pm_max_requests' => $config->pmMaxRequests,
                'runtime.octane_allowed' => $config->topology->allowsOctane(),
                'runtime.strict_backend_affinity' => $config->strictBackendAffinity,
                'runtime.problem_type_prefix' => $projectorConfig->errorUrnPrefix,
                'runtime.problem_emit_legacy_v1' => $projectorConfig->emitLegacyV1Code,
                'runtime.scheduler_lock_store' => $config->schedulerLockStore,
            ]);
            if (! $repository->has('cache.stores.'.$config->schedulerLockStore)) {
                $repository->set(
                    'cache.stores.'.$config->schedulerLockStore,
                    $config->schedulerLockStore === 'database'
                        ? ['driver' => 'database', 'table' => 'cache_locks', 'connection' => null]
                        : ['driver' => 'redis', 'connection' => 'default', 'lock_connection' => 'default'],
                );
            }
            foreach ($config->configOverrides as $key => $value) {
                $repository->set((string) $key, $value);
            }
            if ($config->registerDatabaseConnections) {
                self::registerDatabaseConnections($repository, $config->appId);
            }
        });

        self::registerScheduler($app, $config->topology, $config->schedulerLockStore);

        if ($config->enableContextRequestBoundary) {
            $app->booted(static function (Application $app) use ($config): void {
                self::registerHttpBoundary($app, $config->topology->requiresContextRequestBoundary());
            });
        }

        if ($config->testGuardPrefix !== null) {
            self::registerTestGuard($app, $config->testGuardPrefix);
        }
        foreach ($config->configurators as $configurator) {
            $configurator($app);
        }

        return $app;
    }

    /**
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

    private static function registerScheduler(Application $app, RuntimeTopology $topology, string $lockStore): void
    {
        if ($topology === RuntimeTopology::Distributed) {
            Schedule::alwaysOnOneServer();
        }
        $apply = static function (Schedule $schedule) use ($lockStore): void {
            $schedule->useCache($lockStore);
        };
        $app->afterResolving(Schedule::class, $apply);
        if ($app->resolved(Schedule::class)) {
            $apply($app->make(Schedule::class));
        }
    }

    private static function registerHttpBoundary(Application $app, bool $required): void
    {
        $app->bindIf(ContextRequestBoundaryMiddleware::class, static function (Application $app): ContextRequestBoundaryMiddleware {
            $prefix = $app->make(Repository::class)->get('runtime.problem_type_prefix');

            return new ContextRequestBoundaryMiddleware(
                $app->make(ContextRequestBoundary::class),
                is_string($prefix) && $prefix !== '' ? $prefix : 'urn:flexcms:error:',
            );
        });

        $install = static function (mixed $kernel) use ($app, $required): void {
            if (! $kernel instanceof HttpKernel) {
                return;
            }
            if (! $app->bound(ContextRequestBoundary::class)) {
                if ($required) {
                    throw new RuntimeException('ContextRequestBoundary must be bound before booting the HTTP kernel.');
                }

                return;
            }
            $kernel->prependMiddleware(ContextRequestBoundaryMiddleware::class);
            $kernel->prependMiddleware(self::class);
        };

        if ($app->resolved(HttpKernelContract::class)) {
            $install($app->make(HttpKernelContract::class));

            return;
        }
        $app->afterResolving(HttpKernelContract::class, $install);
    }

    private static function registerDatabaseConnections(Repository $repository, string $appId): void
    {
        $searchPath = $repository->get('database.connections.pgsql.search_path');
        if (! is_string($searchPath) || $searchPath === '') {
            return;
        }

        $rawEnv = $repository->get('runtime.database_env', []);
        /** @var array<string, string|int> $env */
        $env = [];
        if (is_array($rawEnv)) {
            foreach (DatabaseConfigFactory::ENV_KEYS as $key) {
                $value = $rawEnv[$key] ?? null;
                if (is_string($value) || is_int($value)) {
                    $env[$key] = $value;
                }
            }
        }

        foreach (DatabaseConfigFactory::make(str_replace('-', '_', $appId), $searchPath, $env) as $name => $connection) {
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
