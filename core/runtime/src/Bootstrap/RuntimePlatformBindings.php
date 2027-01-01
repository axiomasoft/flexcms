<?php

declare(strict_types=1);

namespace Flex\Runtime\Bootstrap;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Foundation\Config\Laravel\ConfigRegistrar;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\Fpm\FpmChildHygieneGuard;
use Flex\Runtime\ProgressHeartbeat;
use Flex\Runtime\QueueRegistry;
use Flex\Runtime\SqlGuardChain;
use Flex\Runtime\TenantSqlGuard;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use RuntimeException;

/** @internal Registers the shared process infrastructure of a runtime cell. */
final class RuntimePlatformBindings
{
    public static function register(Application $app): void
    {
        ConfigRegistrar::registerHost($app);
        Configuration::register($app, new RedactionSection);
        Configuration::register($app, new TopologySection);
        $enforcePinnedFlags = static function () use ($app): void {
            $config = $app->make(ConfigRepository::class);
            $config->set('cache.serializable_classes', false);
            foreach ($app->make(RuntimeOptions::class)->pinnedConfigFalse as $key) {
                $config->set($key, false);
            }
        };
        $enforcePinnedFlags();
        $app->booting($enforcePinnedFlags);

        $app->singleton(ConnectionHygiene::class);
        $app->singleton(StateMachineSqlGuard::class);
        $app->singleton(TenantSqlGuard::class);
        $app->singleton(SqlGuardChain::class);
        $app->singleton(ProgressHeartbeat::class, static fn (Application $app) => new ProgressHeartbeat($app->storagePath('runtime-progress')));
        $app->singleton(FileSecrets::class, static function (Application $app): FileSecrets {
            $options = $app->make(RuntimeOptions::class);
            if ($options->secretsDir !== null) {
                return new FileSecrets($options->secretsDir);
            }
            if ($options->serviceId === null) {
                throw new RuntimeException('Missing runtime.service_id for FileSecrets mount.');
            }

            return new FileSecrets('/run/secrets/'.$options->serviceId);
        });
        $app->singleton(QueueRegistry::class, static function (Application $app): QueueRegistry {
            $config = $app->make(ConfigRepository::class);

            return new QueueRegistry(
                $app->make(FileSecrets::class),
                $app->make(ConnectionHygiene::class),
                $app->make(QueueFactory::class),
                $app->make(RuntimeOptions::class)->queueNames,
                $config->string('queue.default') === 'sync',
                $config->string('queue.connections.database.queue', 'default'),
            );
        });
        $app->singleton(FpmChildHygieneGuard::class, static fn (Application $app): FpmChildHygieneGuard => new FpmChildHygieneGuard($app->make(RuntimeOptions::class)->fpmRequestTmpDir));
    }
}
