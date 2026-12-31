<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Trust\Clients\PrivateState;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Ramsey\Uuid\Uuid;

final class Host
{
    public static function id(string $type, string $source): string
    {
        return Uuid::isValid($source) && in_array($type, ['installation', 'activation', 'operation'], true)
            ? strtolower($source) : Uuid::uuid5(Uuid::NAMESPACE_URL, "flexcms/$type/$source")->toString();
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
        $storage = dirname($private).'/shared/storage';
        foreach (['framework/cache', 'framework/views', 'framework/sessions', 'logs', 'bootstrap'] as $dir) {
            if (! is_dir("$storage/$dir")) {
                InstallFailure::check(@mkdir("$storage/$dir", 0700, true), 'storage');
            }
        }
        $envVars = [
            'PROFILE' => is_string($host['profile'] ?? null) ? $host['profile'] : '',
            'PROFILE_PLAN_SHA256' => is_string($host['plan'] ?? null) ? $host['plan'] : '',
            'SITES_DEPLOYMENT' => is_string($host['deployment'] ?? null) ? $host['deployment'] : '',
            'SITES_TOPOLOGY' => $private.'/topology.json',
            'APP_SERVICES_CACHE' => "$storage/bootstrap/services.php",
            'APP_PACKAGES_CACHE' => "$storage/bootstrap/packages.php",
            'APP_CONFIG_CACHE' => "$storage/bootstrap/config.php",
            'LARAVEL_STORAGE_PATH' => $storage,
            'DB_CONNECTION' => 'pgsql',
        ];
        foreach ($envVars as $name => $value) {
            putenv("$name=$value");
        }
        $tree = is_string($host['tree'] ?? null) ? $host['tree'] : '';
        $domain = is_string($host['domain'] ?? null) ? $host['domain'] : '';
        $topology = json_decode(InstallIntent::file($private.'/topology.json'), true, flags: JSON_THROW_ON_ERROR);
        $installation = is_array($topology) && is_string($topology['installation'] ?? null) ? $topology['installation'] : '';
        InstallFailure::check($installation !== '', 'topology_installation');
        $app = require $tree.'/bootstrap/app.php';
        if (! $app instanceof Application) {
            throw new InstallFailure('bootstrap_app');
        }
        $app->useStoragePath($storage);
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($private, $host, $domain, $key, $ddl, $storage, $installation): void {
            $config = $app['config'];
            $deployment = is_string($host['deployment'] ?? null) ? $host['deployment'] : '';
            $config->set(['flexcms.installation_id' => $installation, 'flexcms.topology_path' => $private.'/topology.json',
                'flexcms.release.write_barrier_file' => $private.'/write-barrier.json',
                'app.key' => $key, 'app.url' => 'https://'.$domain, 'app.debug' => false,
                'corex.scope.deployment_id' => $deployment, 'corex.scope.control_connection' => 'control',
                'database.default' => 'pgsql', 'session.driver' => 'file', 'session.files' => "$storage/framework/sessions",
                'view.compiled' => "$storage/framework/views", 'cache.default' => 'array', 'queue.default' => 'sync',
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
}
