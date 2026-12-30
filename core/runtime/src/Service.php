<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Runtime\Http\ReadyController;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use PDO;
use Pdo\Pgsql;
use RuntimeException;

final class Service
{
    public static function configure(string $basePath, string $serviceId): ApplicationBuilder
    {
        $manifest = self::parseManifest($basePath, $serviceId);
        $searchPath = SchemaSearchPath::from(array_values(array_unique([...$manifest['schemas'], 'ext'])));
        $namespace = str_replace('-', '_', $serviceId);
        $queues = $manifest['queues'];
        $queueNamespace = $manifest['queueNamespace'] ?? $namespace;
        $role = $manifest['role'];
        $plane = $manifest['plane'];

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

        $builder->create()->afterBootstrapping(LoadConfiguration::class,
            static function (Application $app) use ($namespace, $serviceId, $queues, $queueNamespace, $role, $searchPath, $plane): void {
                /** @var Repository $config */
                $config = $app->make('config');
                $default = $config->get('database.default');
                $connection = $config->get('database.connections.pgsql');
                if (! is_string($default) || ! is_array($connection) || ($connection['driver'] ?? null) !== 'pgsql') {
                    throw new RuntimeException('A PostgreSQL connection is required.');
                }

                $connection['search_path'] = implode(',', $searchPath->schemas);
                $connection['options'] = self::hardenPdoOptions($connection['options'] ?? null);
                $central = $config->get('database.connections.central');
                if ($central === null) {
                    $central = $connection;
                    if ($plane !== 'central') {
                        /** @var array<string, mixed> $centralOverride */
                        $centralOverride = is_array($config->get('runtime.central_db')) ? $config->get('runtime.central_db') : [];
                        $central = array_replace($central, [
                            'url' => null,
                            'database' => $centralOverride['database'] ?? null,
                            'host' => $centralOverride['host'] ?? ($connection['host'] ?? null),
                            'port' => $centralOverride['port'] ?? ($connection['port'] ?? null),
                            'username' => $centralOverride['username'] ?? null,
                            'password' => $centralOverride['password'] ?? null,
                            'search_path' => 'integration,ext,pg_temp',
                        ]);
                    }
                }
                if (! is_array($central) || ($central['driver'] ?? null) !== 'pgsql') {
                    throw new RuntimeException('The central connection must use PostgreSQL.');
                }
                $central['options'] = self::hardenPdoOptions($central['options'] ?? null);
                $allConnections = $config->get('database.connections');
                if (is_array($allConnections)) {
                    foreach ($allConnections as $connName => $connConfig) {
                        if (! is_string($connName) || $connName === 'pgsql' || $connName === 'central') {
                            continue;
                        }
                        if (is_array($connConfig) && ($connConfig['driver'] ?? null) === 'pgsql') {
                            $connConfig['options'] = self::hardenPdoOptions($connConfig['options'] ?? null);
                            $config->set('database.connections.'.$connName, $connConfig);
                        }
                    }
                }
                if (! $app->configurationIsCached() && $config->get('queue.failed.database') === $default) {
                    // The cell scaffold derives this legacy value from DB_CONNECTION.
                    $config->set('queue.failed.database', 'central');
                }

                $config->set([
                    'runtime.service_id' => $serviceId,
                    'runtime.runtime_role' => $role,
                    'runtime.trusted_proxy' => 'local',
                    'runtime.queue_names' => array_map(static fn (string $queue): string => $queueNamespace.':'.$queue, $queues),
                    'runtime.readiness_connection' => $default,
                    'database.connections.pgsql' => $connection,
                    'database.connections.central' => $central,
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
                    'queue.connections.database.queue' => $queueNamespace.':'.$queues[0],
                ]);
                if (! $config->has('tenant.central_cache_stores')) {
                    $config->set('tenant.central_cache_stores', ['central']);
                }
            });

        return $builder;
    }

    /**
     * @return array{schemas: non-empty-list<string>, queues: non-empty-list<string>, role: string, plane: ?string, queueNamespace: ?string}
     */
    private static function parseManifest(string $basePath, string $serviceId): array
    {
        $manifestPath = $basePath.'/service.json';
        if (! is_file($manifestPath) || ($json = file_get_contents($manifestPath)) === false) {
            throw new RuntimeException('Missing service manifest.');
        }
        $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest) || ($manifest['id'] ?? null) !== $serviceId || preg_match('/\A[a-z][a-z0-9-]*\z/', $serviceId) !== 1) {
            throw new RuntimeException('Invalid service manifest identity.');
        }
        $db = is_array($manifest['db'] ?? null) ? $manifest['db'] : [];
        $roles = is_array($db['roles'] ?? null) ? $db['roles'] : [];
        $processes = is_array($manifest['processes'] ?? null) ? $manifest['processes'] : [];
        $worker = is_array($processes['worker'] ?? null) ? $processes['worker'] : [];

        $rawSchemas = $db['schemas'] ?? null;
        $rawQueues = $worker['queues'] ?? null;
        $queueNamespace = $worker['queue_namespace'] ?? null;
        $role = $roles['runtime'] ?? null;
        $plane = $db['plane'] ?? null;

        if (! is_array($rawSchemas) || ! array_is_list($rawSchemas) || $rawSchemas === []
            || ! is_array($rawQueues) || ! array_is_list($rawQueues) || $rawQueues === []
            || ($queueNamespace !== null && (! is_string($queueNamespace) || preg_match('/\A[a-z][a-z0-9_]*\z/', $queueNamespace) !== 1))
            || ! is_string($role) || preg_match('/\A[a-z][a-z0-9_]*_runtime\z/', $role) !== 1
            || ($plane !== null && ! is_string($plane))) {
            throw new RuntimeException('Invalid service manifest schemas, queues or runtime role.');
        }

        $schemas = [];
        foreach ($rawSchemas as $schema) {
            if (! is_string($schema) || $schema === 'public' || $schema === 'pg_temp') {
                throw new RuntimeException('Invalid service schema.');
            }
            $schemas[] = $schema;
        }
        $queues = [];
        foreach ($rawQueues as $queue) {
            if (! is_string($queue) || preg_match('/\A[a-z][a-z0-9-]*\z/', $queue) !== 1) {
                throw new RuntimeException('Invalid service queue name.');
            }
            $queues[] = $queue;
        }

        return ['schemas' => $schemas, 'queues' => $queues, 'role' => $role, 'plane' => $plane, 'queueNamespace' => $queueNamespace];
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function hardenPdoOptions(mixed $rawOptions): array
    {
        $options = is_array($rawOptions) ? $rawOptions : [];
        if (($options[PDO::ATTR_PERSISTENT] ?? false) === true) {
            throw new RuntimeException('Persistent PostgreSQL PDO connections are forbidden.');
        }
        $options[Pgsql::ATTR_DISABLE_PREPARES] = true;
        $options[PDO::ATTR_PERSISTENT] = false;
        $options[PDO::ATTR_EMULATE_PREPARES] = false;

        return $options;
    }
}
