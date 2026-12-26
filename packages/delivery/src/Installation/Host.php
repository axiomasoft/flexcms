<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Delivery\Bootstrap\PrivateState;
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
            $binding = $intent->config[$name.'Db'];
            $topology[$name.'Recovery'] = $binding['marker'];
            $topology[$name.'Database'] = $binding['database'];
            $topology[$name.'Cluster'] = explode('/', (string) $state->{$name.'DbIdentity'})[0];
            $host['connections'][$alias] = $intent->runtime[$name] + $intent->ddl[$name];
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

    public static function application(string $private, array $host, string $key, ?array $ddl = null): Application
    {
        $storage = dirname($private).'/shared/storage';
        foreach (['framework/cache', 'framework/views', 'framework/sessions', 'logs', 'bootstrap'] as $dir) {
            if (! is_dir("$storage/$dir")) {
                InstallFailure::check(@mkdir("$storage/$dir", 0700, true), 'storage');
            }
        }
        foreach (['PROFILE' => $host['profile'], 'PROFILE_PLAN_SHA256' => $host['plan'], 'SITES_DEPLOYMENT' => $host['deployment'],
            'SITES_TOPOLOGY' => $private.'/topology.json', 'APP_SERVICES_CACHE' => "$storage/bootstrap/services.php",
            'APP_PACKAGES_CACHE' => "$storage/bootstrap/packages.php", 'APP_CONFIG_CACHE' => "$storage/bootstrap/config.php",
            'LARAVEL_STORAGE_PATH' => $storage, 'DB_CONNECTION' => 'pgsql'] as $name => $value) {
            putenv("$name=$value");
        }
        $app = require $host['tree'].'/bootstrap/app.php';
        $app->useStoragePath($storage);
        $app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($host, $key, $ddl, $storage) {
            $config = $app['config'];
            $config->set(['app.key' => $key, 'app.url' => 'https://'.$host['domain'], 'app.debug' => false,
                'database.default' => 'pgsql', 'session.driver' => 'file', 'session.files' => "$storage/framework/sessions",
                'view.compiled' => "$storage/framework/views", 'cache.default' => 'array', 'queue.default' => 'sync',
                'hashing.bcrypt.rounds' => 12, 'hashing.rehash_on_login' => false]);
            foreach (PlanInstall::CONNECTIONS as $alias => $name) {
                $spec = $ddl[$name] ?? $host['connections'][$alias];
                $config->set('database.connections.'.$alias, ['driver' => 'pgsql', 'search_path' => 'public',
                    'charset' => 'utf8', 'sslmode' => $spec['sslMode']] + $spec);
            }
        });

        return $app;
    }
}
