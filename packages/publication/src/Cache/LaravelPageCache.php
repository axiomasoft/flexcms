<?php

declare(strict_types=1);

namespace Flex\Publication\Cache;

use ErrorException;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Exceptions\PageCacheWriteFailed;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Filesystem\Filesystem;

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
            $store = $this->cache->getStore();
            if ($store instanceof FileStore && $error->getSeverity() === E_WARNING
                && (str_starts_with($error->getMessage(), 'file_put_contents():')
                    || str_starts_with($error->getMessage(), 'file_put_contents('.$store->path($key).'):'))
                && $this->isDirectFileWrite($error)) {
                throw new PageCacheWriteFailed('Page cache file could not be written.', previous: $error);
            }

            throw $error;
        }
    }

    public function has(string $key): bool
    {
        return $this->cache->has($key);
    }

    private function isDirectFileWrite(ErrorException $error): bool
    {
        // PHP 8.6 can omit the path. Only our direct put chain excludes writes by cache listeners.
        $trace = $error->getTrace();
        $write = array_search('file_put_contents', array_column($trace, 'function'), true);
        if ($write === false) {
            return false;
        }

        $callers = array_slice($trace, $write + 1, 4);

        return array_column($callers, 'class') === [Filesystem::class, FileStore::class, Repository::class, self::class]
            && array_column($callers, 'function') === ['put', 'put', 'put', 'put'];
    }
}
