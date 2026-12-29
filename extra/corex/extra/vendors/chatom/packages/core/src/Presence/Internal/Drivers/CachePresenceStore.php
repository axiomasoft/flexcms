<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chatom\Realtime\Internal\Contracts\HighScalePresenceStore;
use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Cache-backed PresenceStore. TTL is delegated to the cache store via put/has,
 * so an entry self-expires without explicit cleanup.
 *
 * Sharded auxiliary index: keys(pattern) shards the live-key index by the
 * logical prefix before the final ":" segment so per-channel typing and
 * per-prefix presence traffic never serialize on a single global lock.
 */
#[Internal]
final readonly class CachePresenceStore implements HighScalePresenceStore
{
    private const string DIRECTORY_KEY = 'chatom:presence:shards';

    private const string SHARD_PREFIX = 'chatom:presence:idx:';

    private const string ENTRY_PREFIX = 'chatom:presence:';

    public function __construct(
        private Repository $cache,
    ) {}

    public function touch(string $key, int $ttlSeconds): void
    {
        $this->cache->put(
            key: $this->entryKey($key),
            value: ['touched_at' => CarbonImmutable::now()->getTimestamp()],
            ttl: $ttlSeconds,
        );

        $this->addToShard($key);
    }

    public function touchIfAbsent(string $key, int $ttlSeconds): bool
    {
        $payload = ['touched_at' => CarbonImmutable::now()->getTimestamp()];
        $added = $this->cache->add(
            key: $this->entryKey($key),
            value: $payload,
            ttl: $ttlSeconds,
        );

        if (! $added) {
            $this->cache->put(
                key: $this->entryKey($key),
                value: $payload,
                ttl: $ttlSeconds,
            );
        }

        $this->addToShard($key);

        return $added;
    }

    public function forget(string $key): void
    {
        $this->cache->forget(key: $this->entryKey($key));

        $this->removeFromShard($key);
    }

    public function exists(string $key): bool
    {
        return $this->cache->has(key: $this->entryKey($key));
    }

    public function existsMany(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $prefixed = [];

        foreach ($keys as $key) {
            $prefixed[] = $this->entryKey($key);
        }
        $uniquePrefixed = array_values(array_unique($prefixed));
        $values = [];
        foreach ($this->cache->getMultiple($uniquePrefixed) as $cacheKey => $value) {
            $values[$cacheKey] = $value;
        }
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = ($values[$this->entryKey($key)] ?? null) !== null;
        }

        return $result;
    }

    public function keys(string $pattern): array
    {
        $matched = [];

        foreach ($this->matchingShards($pattern) as $shard) {
            foreach ($this->liveShard($shard) as $key) {
                if (fnmatch($pattern, $key)) {
                    $matched[] = $key;
                }
            }
        }

        return $matched;
    }

    public function lastTouchedAt(string $key): ?CarbonInterface
    {
        /** @var array{touched_at: int|float}|null $entry */
        $entry = $this->cache->get(key: $this->entryKey($key));

        if ($entry === null) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp($entry['touched_at']);
    }

    /**
     * Reads one shard index and prunes expired members.
     *
     * @return array<int, string>
     */
    private function liveShard(string $shard): array
    {
        $shardKey = $this->shardKey($shard);
        $becameEmpty = false;

        $live = $this->withLock($shardKey.':lock', function () use ($shardKey, &$becameEmpty): array {
            $index = $this->shardIndex($shardKey);

            if ($index === []) {
                $becameEmpty = true;

                return [];
            }

            $liveMap = $this->existsMany($index);
            $live = array_values(array_filter(
                $index,
                static fn (string $key): bool => $liveMap[$key] ?? false,
            ));

            if ($live === []) {
                $this->cache->forget($shardKey);
                $becameEmpty = true;
            } elseif (count($live) !== count($index)) {
                $this->cache->forever(key: $shardKey, value: $live);
            }

            return $live;
        });

        if ($becameEmpty) {
            $this->unregisterShard($shard);
        }

        return $live;
    }

    private function addToShard(string $key): void
    {
        $shard = $this->shardForKey($key);
        $shardKey = $this->shardKey($shard);

        if (in_array($key, $this->shardIndex($shardKey), strict: true)) {
            return;
        }

        $added = false;

        $this->withLock($shardKey.':lock', function () use ($key, $shardKey, &$added): void {
            $index = $this->shardIndex($shardKey);

            if (in_array($key, $index, strict: true)) {
                return;
            }

            $index[] = $key;
            $this->cache->forever(key: $shardKey, value: $index);
            $added = true;
        });

        if ($added) {
            $this->registerShard($shard);
        }
    }

    private function removeFromShard(string $key): void
    {
        $shard = $this->shardForKey($key);
        $shardKey = $this->shardKey($shard);
        $becameEmpty = false;

        $this->withLock($shardKey.':lock', function () use ($key, $shardKey, &$becameEmpty): void {
            $existing = $this->shardIndex($shardKey);

            if ($existing === []) {
                $becameEmpty = true;

                return;
            }

            $index = array_values(array_filter(
                $existing,
                static fn (string $indexed): bool => $indexed !== $key,
            ));

            if ($index === []) {
                $this->cache->forget($shardKey);
                $becameEmpty = true;
            } elseif (count($index) !== count($existing)) {
                $this->cache->forever(key: $shardKey, value: $index);
            }
        });

        if ($becameEmpty) {
            $this->unregisterShard($shard);
        }
    }

    private function registerShard(string $shard): void
    {
        /** @var array<string, true> $directory */
        $directory = $this->cache->get(key: self::DIRECTORY_KEY, default: []);

        if (isset($directory[$shard])) {
            return;
        }

        $this->withLock(self::DIRECTORY_KEY.':lock', function () use ($shard): void {
            /** @var array<string, true> $current */
            $current = $this->cache->get(key: self::DIRECTORY_KEY, default: []);

            if (isset($current[$shard])) {
                return;
            }

            $current[$shard] = true;
            $this->cache->forever(key: self::DIRECTORY_KEY, value: $current);
        });
    }

    private function unregisterShard(string $shard): void
    {
        /** @var array<string, true> $directory */
        $directory = $this->cache->get(key: self::DIRECTORY_KEY, default: []);

        if (! isset($directory[$shard])) {
            return;
        }

        $shardKey = $this->shardKey($shard);

        $this->withLock(self::DIRECTORY_KEY.':lock', function () use ($shard, $shardKey): void {
            if ($this->shardIndex($shardKey) !== []) {
                return;
            }

            /** @var array<string, true> $current */
            $current = $this->cache->get(key: self::DIRECTORY_KEY, default: []);

            if (! isset($current[$shard])) {
                return;
            }

            unset($current[$shard]);
            $this->cache->forever(key: self::DIRECTORY_KEY, value: $current);
        });
    }

    /** @return list<string> */
    private function matchingShards(string $pattern): array
    {
        /** @var array<string, true> $directory */
        $directory = $this->cache->get(key: self::DIRECTORY_KEY, default: []);
        $shards = [];
        $wildcardPos = strcspn($pattern, '*?[');
        $fixedPrefix = substr($pattern, 0, $wildcardPos);

        foreach (array_keys($directory) as $shard) {
            $shardPrefix = $shard === 'default' ? '' : $shard.':';

            if ($fixedPrefix === '' || str_starts_with($shardPrefix, $fixedPrefix) || str_starts_with($fixedPrefix, $shardPrefix)) {
                $shards[] = $shard;
            }
        }

        return $shards;
    }

    private function shardForKey(string $key): string
    {
        $pos = strrpos($key, ':');

        return $pos === false ? 'default' : substr($key, 0, $pos);
    }

    private function shardKey(string $shard): string
    {
        return self::SHARD_PREFIX.hash('sha256', $shard);
    }

    /** @template T
     * @param  Closure(): T  $change
     * @return T
     */
    private function withLock(string $lockKey, Closure $change): mixed
    {
        if ($this->cache instanceof CacheRepository && $this->cache->getStore() instanceof LockProvider) {
            return $this->cache->getStore()->lock($lockKey, 5)->block(5, $change);
        }

        if (! method_exists($this->cache, 'lock')) {
            return $change();
        }

        $lock = $this->cache->lock($lockKey, 5);

        if (! $lock instanceof Lock) {
            throw new LogicException('Presence index requires a cache lock.');
        }

        return $lock->block(5, $change);
    }

    /**
     * @return list<string>
     */
    private function shardIndex(string $shardKey): array
    {
        /** @var array<int, string> $index */
        $index = $this->cache->get(key: $shardKey, default: []);

        return array_values($index);
    }

    private function entryKey(string $key): string
    {
        return self::ENTRY_PREFIX.$key;
    }
}
