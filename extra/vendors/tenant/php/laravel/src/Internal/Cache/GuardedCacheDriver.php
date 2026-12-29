<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Cache;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Redis\RedisManager;
use Packman\Attributes\Internal;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Runtime\SafeTenantRuntime;

/** @internal Builds guarded cache repositories bound to the active runtime generation. */
#[Internal]
final readonly class GuardedCacheDriver
{
    public function __construct(private SafeTenantRuntime $owner) {}

    /** @param array<mixed> $config */
    public function make(Container $container, array $config): CacheRepository
    {
        $guard = $this->owner->guard();
        $prefix = $config['prefix'] ?? '';
        $connection = $config['connection'] ?? '';
        $lockConnection = $config['lock_connection'] ?? $connection;
        $serialize = $config['serialize'] ?? false;

        if (! is_string($prefix) || ! is_string($connection) || ! is_string($lockConnection) || ! is_bool($serialize)) {
            throw new TenantFailure('facility_configuration');
        }

        $serializableClasses = self::serializableClasses($container);

        $raw = match ($config['tenant_driver'] ?? null) {
            'array' => new ArrayStore($serialize, $serializableClasses),
            'redis' => new RedisStore(FrameworkConfig::service($container, 'redis', RedisManager::class), $prefix, $connection, $serializableClasses),
            default => throw new TenantFailure('facility_configuration'),
        };

        if ($raw instanceof RedisStore) {
            $raw->setLockConnection($lockConnection);
        }

        $guarded = new GuardedCache($raw, $guard);
        if ($container->bound('cache')) {
            return FrameworkConfig::service($container, 'cache', CacheManager::class)->repository($guarded, $config);
        }

        return new CacheRepository($guarded);
    }

    /** @return array<int, class-string>|bool|null */
    private static function serializableClasses(Container $container): array|bool|null
    {
        if (! $container->bound('config')) {
            return null;
        }
        $configured = FrameworkConfig::service($container, 'config', ConfigRepository::class)->get('cache.serializable_classes');
        if ($configured === null || is_bool($configured)) {
            return $configured;
        }
        if (! is_array($configured)) {
            throw new TenantFailure('facility_configuration');
        }
        $classes = [];
        foreach ($configured as $class) {
            if (! is_string($class) || $class === '' || ! class_exists($class)) {
                throw new TenantFailure('facility_configuration');
            }
            $classes[] = $class;
        }

        return $classes;
    }
}
