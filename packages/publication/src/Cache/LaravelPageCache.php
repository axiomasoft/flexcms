<?php

declare(strict_types=1);

namespace Flex\Publication\Cache;

use ErrorException;
use Flex\Publication\Contracts\PageCache;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * Release and restore epoch provide logical invalidation. The store owns expiry.
 * No shared index or worker-local state is needed, even for simultaneous fills.
 */
final readonly class LaravelPageCache implements PageCache
{
    public const int DEFAULT_TTL_SECONDS = 3600;

    public function __construct(
        private CacheRepository $cache,
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {}

    public function get(string $key): ?array
    {
        $value = $this->cache->get($key);

        return is_array($value) ? $value : null;
    }

    public function put(string $key, array $value): bool
    {
        try {
            return $this->cache->put($key, $value, max(1, min($this->ttlSeconds, 86400 * 7)));
        } catch (ErrorException $error) {
            // Laravel promotes FileStore's failed write to an exception before put can return false.
            // Keep exceptions from listeners, serialization and other stores visible.
            $trace = $error->getTrace();
            if ($error->getSeverity() !== E_WARNING
                || ! in_array(FileStore::class, array_column($trace, 'class'), true)
                || ! in_array('file_put_contents', array_column($trace, 'function'), true)) {
                throw $error;
            }

            return false;
        }
    }

    public function has(string $key): bool
    {
        return $this->cache->has($key);
    }
}
