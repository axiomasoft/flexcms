<?php

declare(strict_types=1);

namespace Flex\Publication\Cache;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Runtime\Resettable;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Internal\CanonicalJson;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;

/**
 * Persistent release-keyed safe page cache backed by Laravel Cache Repository.
 * Keys entries by (installation, site, epoch, release_no, path, locale) with bounded TTL
 * and atomic release pointer switching so cached structural entries survive PHP-FPM requests.
 */
final class LaravelPageCache implements PageCache, Resettable
{
    public const int DEFAULT_TTL_SECONDS = 3600;

    public const int MAX_TRACKED_KEYS = 10000;

    private const string INDEX_KEY = 'pub:page-cache:index';

    /** @var array<string, true> */
    private array $localKeys = [];

    public function __construct(
        private readonly ?CacheRepository $cache = null,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private readonly ?string $storeName = null,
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

    public function switchRelease(ExecutionContext $scope, int $releaseNo): void
    {
        $ttl = $this->boundedTtl();
        $this->store()->put($this->releasePointerKey($scope), $releaseNo, $ttl);
    }

    public function activeRelease(ExecutionContext $scope): ?int
    {
        $value = $this->store()->get($this->releasePointerKey($scope));

        return is_int($value) ? $value : null;
    }

    public function switchGeneration(ExecutionContext $scope, int $generation): void
    {
        $this->switchRelease($scope, $generation);
    }

    public function activeGeneration(ExecutionContext $scope): ?int
    {
        return $this->activeRelease($scope);
    }

    public function get(string $key): ?array
    {
        $value = $this->store()->get($key);

        return is_array($value) ? $value : null;
    }

    public function put(string $key, array $value): void
    {
        $ttl = $this->boundedTtl();
        $store = $this->store();
        $store->put($key, $value, $ttl);
        $this->trackKey($store, $key, $ttl);
    }

    public function has(string $key): bool
    {
        return $this->store()->has($key);
    }

    public function keys(): array
    {
        $indexed = $this->readIndex($this->store());
        $all = array_values(array_unique([...array_keys($this->localKeys), ...$indexed]));
        sort($all, SORT_STRING);

        return $all;
    }

    public function clear(): void
    {
        $store = $this->store();
        foreach ($this->keys() as $key) {
            $store->forget($key);
        }
        $store->forget(self::INDEX_KEY);
        $this->localKeys = [];
    }

    public function reset(): void
    {
        $this->localKeys = [];
    }

    private function releasePointerKey(ExecutionContext $scope): string
    {
        return 'pub:rel-ptr:'.CanonicalJson::hash([
            $scope->installationId,
            $scope->scope->scopeId,
            $scope->restoreEpoch,
        ]);
    }

    private function boundedTtl(): int
    {
        return max(1, min($this->ttlSeconds, 86400 * 7));
    }

    private function store(): CacheRepository
    {
        if ($this->cache instanceof Repository) {
            return $this->cache;
        }
        $configured = $this->storeName ?? (function_exists('config') ? config('publication.page_cache_store') : null);

        return is_string($configured) && $configured !== ''
            ? Cache::store($configured)
            : Cache::store();
    }

    /** @return list<string> */
    private function readIndex(CacheRepository $store): array
    {
        $raw = $store->get(self::INDEX_KEY);
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, 'is_string'));
    }

    private function trackKey(CacheRepository $store, string $key, int $ttl): void
    {
        if (isset($this->localKeys[$key])) {
            return;
        }
        if (count($this->localKeys) >= self::MAX_TRACKED_KEYS) {
            $this->localKeys = array_slice($this->localKeys, -(self::MAX_TRACKED_KEYS - 1), null, true);
        }
        $this->localKeys[$key] = true;
        $indexed = $this->readIndex($store);
        if (! in_array($key, $indexed, true)) {
            $indexed[] = $key;
            if (count($indexed) > self::MAX_TRACKED_KEYS) {
                $indexed = array_slice($indexed, -self::MAX_TRACKED_KEYS);
            }
            $store->put(self::INDEX_KEY, $indexed, max($ttl, 3600));
        }
    }
}
