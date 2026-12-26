<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Cache;

use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;

/**
 * Persistent generation-keyed safe page cache backed by Laravel Cache Repository (C4).
 * Keys entries by (installation, site, epoch, generation, path, locale) with bounded TTL
 * and atomic generation pointer switching so cached structural entries survive PHP-FPM requests.
 */
final class LaravelPageCache implements PageCache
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
     * Builds a deterministic cache key scoped to (installation, site, epoch, generation, path, locale).
     */
    public static function buildKey(
        SiteScope $scope,
        int $generation,
        string $path,
        string $locale,
        string $representation = 'html',
        int $contractVersion = 1,
    ): string {
        $physicalScope = sprintf(
            '%s:%s:%d:%s',
            $scope->physical->deploymentId,
            $scope->physical->bindingId,
            $scope->physical->bindingGeneration,
            $scope->physical->accountIncarnation,
        );
        $rawChannel = is_array($scope->channel) ? ($scope->channel['channel'] ?? null) : null;
        $channel = is_string($rawChannel) ? $rawChannel : 'cms';

        return 'pub:page:'.CanonicalJson::hash([
            $physicalScope,
            $scope->installationId,
            $scope->siteId,
            $scope->physical->restoreEpoch,
            $generation,
            $path,
            $locale,
            $channel,
            $representation,
            $contractVersion,
        ]);
    }

    /**
     * Atomically switches the active generation pointer for a site scope.
     * Existing entries under previous generations become unreachable immediately without mass deletes.
     */
    public function switchGeneration(SiteScope $scope, int $generation): void
    {
        $ttl = $this->boundedTtl();
        $this->store()->put($this->generationPointerKey($scope), $generation, $ttl);
    }

    public function activeGeneration(SiteScope $scope): ?int
    {
        $value = $this->store()->get($this->generationPointerKey($scope));

        return is_int($value) ? $value : null;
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

    private function generationPointerKey(SiteScope $scope): string
    {
        return 'pub:gen-ptr:'.CanonicalJson::hash([
            $scope->installationId,
            $scope->siteId,
            $scope->physical->restoreEpoch,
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
