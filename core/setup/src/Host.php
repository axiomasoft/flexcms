<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Trust\Clients\Data\InstallLocation;
use Flex\Trust\Clients\PrivateState;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Ramsey\Uuid\Uuid;

final class Host
{
    public const string RESTORE_EPOCH_FILE = 'restore-epoch';

    public static function id(string $type, string $source): string
    {
        return Uuid::isValid($source) && in_array($type, ['installation', 'activation', 'operation'], true)
            ? strtolower($source) : Uuid::uuid5(Uuid::NAMESPACE_URL, "flexcms/$type/$source")->toString();
    }

    public static function discoverPrivateDir(string $appRoot): ?string
    {
        foreach (['FLEXCMS_PRIVATE_DIR', 'FLEXCMS_CLOSED_POOL'] as $envName) {
            $value = getenv($envName);
            if (is_string($value) && $value !== '') {
                return rtrim($value, '/');
            }
        }

        $root = rtrim($appRoot, '/');
        $candidates = [
            dirname($root).'/private',
            dirname($root, 2).'/private',
        ];
        if (basename(dirname($root, 2)) === 'staging') {
            $candidates[] = dirname($root, 3);
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate.'/host.json') && is_file($candidate.'/topology.json')) {
                return $candidate;
            }
        }

        return null;
    }

    public static function fromPrivateDir(string $privateDir): Application
    {
        $private = rtrim($privateDir, '/');
        $host = json_decode(InstallIntent::file($private.'/host.json'), true, flags: JSON_THROW_ON_ERROR);
        InstallFailure::check(is_array($host), 'host_invalid');
        /** @var array<string, mixed> $host */
        $location = new InstallLocation(dirname($private));
        $key = trim(InstallIntent::file($location->appKeyPath()));

        return self::application($private, $host, $key);
    }

    /** @param array<mixed> $topology */
    public static function readRestoreEpoch(string $privateDir, array $topology = []): string
    {
        $path = rtrim($privateDir, '/').'/'.self::RESTORE_EPOCH_FILE;
        if (file_exists($path) || is_link($path)) {
            $epoch = trim(InstallIntent::file($path));
            InstallFailure::check(preg_match('/\A[0-9a-f]{64}\z/D', $epoch) === 1, 'restore_epoch');

            return $epoch;
        }

        $fromTopology = $topology['restoreEpoch'] ?? null;
        if (is_string($fromTopology) && preg_match('/\A[0-9a-f]{64}\z/D', $fromTopology) === 1) {
            return $fromTopology;
        }

        return ConfiguredInstallation::INITIAL_EPOCH;
    }

    public static function syncRestoreEpoch(string $restoreEpoch, ?string $privateDir = null): void
    {
        InstallFailure::check(preg_match('/\A[0-9a-f]{64}\z/D', $restoreEpoch) === 1, 'restore_epoch');

        if ($privateDir !== null && $privateDir !== '' && is_dir($privateDir)) {
            $path = rtrim($privateDir, '/').'/'.self::RESTORE_EPOCH_FILE;
            (new PrivateState)->atomicWriteAndVerify($path, $restoreEpoch."\n", 0600);
        }

        putenv('FLEXCMS_RESTORE_EPOCH='.$restoreEpoch);

        if (function_exists('app')) {
            $app = app();
            if ($app->bound('config')) {
                $app->make('config')->set('flexcms.restore_epoch', $restoreEpoch);
            }
            if ($app->bound(ConfiguredInstallation::class)) {
                $app->forgetInstance(ConfiguredInstallation::class);
            }
        }
    }

    public static function boot(InstallIntent $intent): Application
    {
        $state = $intent->state;
        $private = $intent->location->privateDir;
        $id = self::id('installation', $state->installationId);
        $site = self::id('site', $id);
        $topology = [
            'deployment' => self::id('deployment', $id), 'installation' => $id,
            'channels' => $intent->receipt->profile === 'store'
                ? [$site => ['storeId' => $site, 'sellerId' => self::id('account', $id), 'channel' => 'retail']] : [],
        ];
        $host = ['plan' => $intent->planHash, 'profile' => $intent->receipt->profile, 'domain' => $intent->receipt->domain,
            'release' => $state->desiredRelease, 'deployment' => $topology['deployment'], 'tree' => $state->verifiedTreePath];
        foreach (PlanInstall::CONNECTIONS as $alias => $name) {
            /** @var array<string, mixed> $binding */
            $binding = $intent->config[$name.'Db'];
            $topology[$name.'Recovery'] = $binding['marker'];
            $topology[$name.'Database'] = $binding['database'];
            $identity = $name === 'app' ? $state->appDbIdentity : $state->controlDbIdentity;
            $topology[$name.'Cluster'] = explode('/', (string) $identity)[0];
            $runtimeSpec = is_array($intent->runtime[$name] ?? null) ? $intent->runtime[$name] : [];
            $ddlSpec = is_array($intent->ddl[$name] ?? null) ? $intent->ddl[$name] : [];
            $host['connections'][$alias] = $runtimeSpec + $ddlSpec;
        }
        InstallFailure::check($topology['appCluster'] !== $topology['controlCluster']
            && $topology['appRecovery'] !== $topology['controlRecovery'], 'isolation');
        foreach (['topology' => $topology, 'host' => $host] as $name => $data) {
            $path = "$private/$name.json";
            if (file_exists($path) || is_link($path)) {
                InstallFailure::check(InstallIntent::file($path) === json_encode($data, JSON_THROW_ON_ERROR), 'host_drift');
            } else {
                (new PrivateState)->atomicWriteAndVerify($path, json_encode($data, JSON_THROW_ON_ERROR), 0600);
            }
        }
        putenv('SITES_INSTALLER_ID='.self::id('subject', $id));

        return self::application($private, $host, $intent->key, $intent->ddl);
    }

    /**
     * @param  array<string, mixed>  $host
     * @param  array<string, array<string, mixed>>|null  $ddl
     */
    public static function application(string $private, array $host, string $key, ?array $ddl = null): Application
    {
        $release = self::validateReleaseId($host['release'] ?? null);
        $cacheDriver = self::driverName($host['cache'] ?? null, 'array', 'host_cache_invalid');
        $queueDriver = self::driverName($host['queue'] ?? null, 'sync', 'host_queue_invalid');
        $storage = dirname($private).'/shared/storage';
        $bootstrapCacheDir = "$storage/bootstrap/$release";
        foreach (['framework/cache', 'framework/cache/data', 'framework/views', 'framework/sessions', 'logs', "bootstrap/$release"] as $dir) {
            if (! is_dir("$storage/$dir")) {
                InstallFailure::check(@mkdir("$storage/$dir", 0700, true), 'storage');
            }
        }
        $topology = json_decode(InstallIntent::file($private.'/topology.json'), true, flags: JSON_THROW_ON_ERROR);
        InstallFailure::check(is_array($topology), 'topology_invalid');
        $installation = is_string($topology['installation'] ?? null) ? $topology['installation'] : '';
        InstallFailure::check($installation !== '', 'topology_installation');
        $restoreEpoch = self::readRestoreEpoch($private, $topology);
        $envVars = [
            'PROFILE' => is_string($host['profile'] ?? null) ? $host['profile'] : '',
            'PROFILE_PLAN_SHA256' => is_string($host['plan'] ?? null) ? $host['plan'] : '',
            'SITES_DEPLOYMENT' => is_string($host['deployment'] ?? null) ? $host['deployment'] : '',
            'SITES_TOPOLOGY' => $private.'/topology.json',
            'FLEXCMS_RESTORE_EPOCH' => $restoreEpoch,
            'APP_SERVICES_CACHE' => "$bootstrapCacheDir/services.php",
            'APP_PACKAGES_CACHE' => "$bootstrapCacheDir/packages.php",
            'APP_CONFIG_CACHE' => "$bootstrapCacheDir/config.php",
            'APP_ROUTES_CACHE' => "$bootstrapCacheDir/routes-v7.php",
            'APP_EVENTS_CACHE' => "$bootstrapCacheDir/events.php",
            'CACHE_STORE' => $cacheDriver,
            'QUEUE_CONNECTION' => $queueDriver,
            'LARAVEL_STORAGE_PATH' => $storage,
            'DB_CONNECTION' => 'pgsql',
        ];
        foreach ($envVars as $name => $value) {
            putenv("$name=$value");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
        $tree = is_string($host['tree'] ?? null) ? $host['tree'] : '';
        $domain = is_string($host['domain'] ?? null) ? $host['domain'] : '';
        $app = require $tree.'/bootstrap/app.php';
        if (! $app instanceof Application) {
            throw new InstallFailure('bootstrap_app');
        }
        $app->useStoragePath($storage);
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($private, $host, $domain, $key, $ddl, $storage, $installation, $restoreEpoch, $cacheDriver, $queueDriver): void {
            $config = $app['config'];
            $deployment = is_string($host['deployment'] ?? null) ? $host['deployment'] : '';
            $config->set(['flexcms.installation_id' => $installation, 'flexcms.restore_epoch' => $restoreEpoch,
                'flexcms.topology_path' => $private.'/topology.json',
                'flexcms.trust_roots_path' => $private.'/trust-roots.json',
                'flexcms.release.write_barrier_file' => $private.'/write-barrier.json',
                'app.key' => $key, 'app.url' => 'https://'.$domain, 'app.debug' => false,
                'corex.scope.deployment_id' => $deployment, 'corex.scope.control_connection' => 'control',
                'database.default' => 'pgsql', 'session.driver' => 'file', 'session.files' => "$storage/framework/sessions",
                'view.compiled' => "$storage/framework/views", 'cache.default' => $cacheDriver, 'queue.default' => $queueDriver,
                'hashing.bcrypt.rounds' => 12, 'hashing.rehash_on_login' => false]);
            $connections = is_array($host['connections'] ?? null) ? $host['connections'] : [];
            foreach (PlanInstall::CONNECTIONS as $alias => $name) {
                $spec = $ddl[$name] ?? (is_array($connections[$alias] ?? null) ? $connections[$alias] : []);
                $config->set('database.connections.'.$alias, ['driver' => 'pgsql', 'search_path' => 'public',
                    'charset' => 'utf8', 'sslmode' => $spec['sslMode'] ?? 'prefer'] + $spec);
                $config->set('corex-operations.schema.'.($name === 'app' ? 'tenant' : 'budget').'.database', $spec['database'] ?? null);
            }
        });

        return $app;
    }

    private static function validateReleaseId(mixed $raw): string
    {
        InstallFailure::check(is_string($raw), 'release_id_invalid');
        $release = trim($raw);
        InstallFailure::check(
            ! in_array($release, ['', '.', '..'], true) && preg_match('/\A[A-Za-z0-9._+-]{1,128}\z/', $release) === 1,
            'release_id_invalid',
        );

        return $release;
    }

    private static function driverName(mixed $raw, string $default, string $errorCode): string
    {
        if ($raw === null) {
            return $default;
        }
        InstallFailure::check(is_string($raw), $errorCode);
        $driver = trim($raw);
        InstallFailure::check(preg_match('/\A[a-z0-9_-]{1,32}\z/', $driver) === 1, $errorCode);

        return $driver;
    }
}
