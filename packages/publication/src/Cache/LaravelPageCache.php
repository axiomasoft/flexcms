<?php

declare(strict_types=1);

namespace Flex\Publication\Cache;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Internal\CanonicalJson;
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

    /**
     * Builds a deterministic cache key scoped to (installation, site, epoch, release_no, path, locale).
     */
    public static function buildKey(
        ExecutionContext $scope,
        int $releaseNo,
        string $path,
        string $locale,
        string $representation = 'html',
        int $contractVersion = 1,
    ): string {
        return 'pub:page:'.CanonicalJson::hash([
            $scope->tenantId,
            $scope->appId,
            $scope->installationId,
            $scope->scope->scopeId,
            $scope->restoreEpoch,
            $releaseNo,
            $path,
            $locale,
            $scope->channel,
            $representation,
            $contractVersion,
        ]);
    }

    public function get(string $key): ?array
    {
        $value = $this->cache->get($key);

        return is_array($value) ? $value : null;
    }

    public function put(string $key, array $value): void
    {
        $this->cache->put($key, $value, max(1, min($this->ttlSeconds, 86400 * 7)));
    }

    public function has(string $key): bool
    {
        return $this->cache->has($key);
    }
}
