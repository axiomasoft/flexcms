<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use RuntimeException;

final class TestEnvironment
{
    public static function configure(Application $app, TestGuardConfig $guard): void
    {
        if (getenv('CHASSIS_UNIT_TEST') !== '1' && getenv('APP_ENV') !== 'testing') {
            return;
        }

        if (getenv('CHASSIS_UNIT_TEST') === '1') {
            foreach (['DB_URL', 'REDIS_URL'] as $variable) {
                foreach ([getenv($variable), $_ENV[$variable] ?? '', $_SERVER[$variable] ?? ''] as $value) {
                    if ($value !== false && $value !== '') {
                        throw new RuntimeException('Connection URLs are forbidden in unit tests.');
                    }
                }
            }
            foreach (['DB', 'REDIS'] as $target) {
                if (! self::matchesEnv($target.'_HOST', '127.0.0.1') || ! self::matchesEnv($target.'_PORT', '1')) {
                    throw new RuntimeException('Unit tests require the PostgreSQL and Redis sinkhole.');
                }
            }
            if ($app->configurationIsCached()
                || is_file($app->bootstrapPath('cache/config.php'))
                || is_file($app->getCachedConfigPath())) {
                throw new RuntimeException('Cached configuration is forbidden in unit tests.');
            }
        }

        $runStorage = $app->storagePath('runs/'.$guard->runId());
        $app->useStoragePath($runStorage);
        foreach (['framework/views', 'framework/cache', 'logs'] as $subdir) {
            $dir = $runStorage.'/'.$subdir;
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
        if (getenv('CHASSIS_UNIT_TEST') === '1') {
            $app->afterBootstrapping(LoadConfiguration::class,
                static function (Application $application): void {
                    $config = $application->make(Repository::class);
                    $connections = $config->get('database.connections', []);
                    if (is_array($connections)) {
                        foreach ($connections as $name => $connection) {
                            if (! is_string($name) || ! is_array($connection)) {
                                continue;
                            }
                            if ($name === 'central' || ($connection['driver'] ?? null) === 'pgsql') {
                                $config->set('database.connections.'.$name, array_replace($connection, [
                                    'host' => '127.0.0.1', 'port' => '1', 'url' => null, 'read' => null, 'write' => null,
                                ]));
                            }
                        }
                    }
                    foreach (['default', 'cache', 'central', 'session'] as $name) {
                        $config->set('database.redis.'.$name.'.host', '127.0.0.1');
                        $config->set('database.redis.'.$name.'.port', '1');
                        $config->set('database.redis.'.$name.'.url', null);
                    }
                });
        }
    }

    private static function matchesEnv(string $name, string $expected): bool
    {
        if (getenv($name) !== $expected) {
            return false;
        }
        if (array_key_exists($name, $_ENV) && $_ENV[$name] !== $expected) {
            return false;
        }
        if (array_key_exists($name, $_SERVER) && $_SERVER[$name] !== $expected) {
            return false;
        }

        return true;
    }
}
