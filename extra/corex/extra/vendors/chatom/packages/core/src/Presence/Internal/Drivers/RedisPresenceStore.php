<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chatom\Realtime\Internal\Contracts\HighScalePresenceStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Packman\Attributes\Internal;

/**
 * Redis-backed PresenceStore for multi-process / multi-server deployments, where
 * the in-memory ArrayPresenceStore (single process) and the index-juggling
 * CachePresenceStore cannot share state. Each presence key is a Redis string
 * holding its touched-at unix timestamp, with the TTL delegated to Redis via
 * `SETEX`, so an entry self-expires without explicit cleanup — exactly the
 * ephemeral semantics presence/typing need.
 *
 * The connection is resolved lazily, per command, through the injected Redis
 * factory: building the store never opens a socket, so `presenceStore('redis')`
 * resolves cleanly even where no live Redis is reachable (tests/CI). The actual
 * connection is only touched when a presence operation runs.
 */
#[Internal]
final readonly class RedisPresenceStore implements HighScalePresenceStore
{
    private const string PREFIX = 'chatom:presence:';

    private const int MGET_CHUNK_SIZE = 500;

    private const int SCAN_COUNT = 200;

    private const string TOUCH_IF_ABSENT_LUA = <<<'LUA'
local created = redis.call('SET', KEYS[1], ARGV[2], 'EX', tonumber(ARGV[1]), 'NX')
if created then
  return 1
end
redis.call('SETEX', KEYS[1], tonumber(ARGV[1]), ARGV[2])
return 0
LUA;

    public function __construct(
        private RedisFactory $redis,
        private ?string $connection = null,
    ) {}

    public function touch(string $key, int $ttlSeconds): void
    {
        // SETEX, not SET key value EX ttl. phpredis 6 exposes Redis::set() with
        // three parameters, so the four-argument form throws ArgumentCountError
        // before the key is written. Predis accepts both; SETEX is the same call.
        $this->connection()->command('setex', [
            $this->namespaced(key: $key),
            $ttlSeconds,
            (string) CarbonImmutable::now()->getTimestamp(),
        ]);
    }

    public function touchIfAbsent(string $key, int $ttlSeconds): bool
    {
        $connection = $this->connection();
        $namespaced = $this->namespaced(key: $key);
        $timestamp = (string) CarbonImmutable::now()->getTimestamp();

        $created = $connection instanceof PhpRedisConnection || $connection instanceof PredisConnection
            ? $connection->eval(self::TOUCH_IF_ABSENT_LUA, 1, $namespaced, $ttlSeconds, $timestamp)
            : $connection->command('eval', [self::TOUCH_IF_ABSENT_LUA, 1, $namespaced, $ttlSeconds, $timestamp]);

        return (int) (is_scalar($created) ? $created : 0) === 1;
    }

    public function forget(string $key): void
    {
        $this->connection()->command('del', [$this->namespaced(key: $key)]);
    }

    public function exists(string $key): bool
    {
        /** @var int|bool $exists Redis clients return a count or a boolean. */
        $exists = $this->connection()->command('exists', [$this->namespaced(key: $key)]);

        return (int) $exists > 0;
    }

    public function existsMany(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $connection = $this->connection();
        $result = [];

        foreach (array_chunk(array_values(array_unique($keys)), self::MGET_CHUNK_SIZE) as $chunk) {
            $namespaced = array_map(fn (string $key): string => $this->namespaced(key: $key), $chunk);
            /** @var array<int, mixed> $values */
            $values = $connection->command('mget', [$namespaced]);

            foreach ($chunk as $index => $key) {
                $value = $values[$index] ?? null;
                $result[$key] = is_string($value) && $value !== '';
            }
        }

        return $result;
    }

    public function keys(string $pattern): array
    {
        $connection = $this->connection();
        $cursor = 0;
        $matched = [];

        do {
            $scan = $connection instanceof PhpRedisConnection || $connection instanceof PredisConnection
                ? $connection->scan($cursor, ['match' => self::PREFIX.$pattern, 'count' => self::SCAN_COUNT])
                : $connection->command('scan', [$cursor, ['match' => self::PREFIX.$pattern, 'count' => self::SCAN_COUNT]]);

            if (! is_array($scan) || count($scan) < 2) {
                break;
            }

            $nextCursor = $scan[0];
            $batch = is_array($scan[1]) ? $scan[1] : [];

            foreach ($batch as $foundKey) {
                if (is_string($foundKey)) {
                    $matched[] = $this->stripNamespace(key: $foundKey);
                }
            }

            $cursor = is_int($nextCursor) || is_string($nextCursor) ? (int) $nextCursor : 0;
        } while ($cursor !== 0);

        return array_values(array_unique($matched));
    }

    public function lastTouchedAt(string $key): ?CarbonInterface
    {
        // phpredis returns false for a missing key. Predis returns null. A non-string
        // is absent: (int) false is 0 and would otherwise surface as 1970-01-01.
        $value = $this->connection()->command('get', [$this->namespaced(key: $key)]);

        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::createFromTimestamp((int) $value);
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->redis->connection($this->connection);

        return $connection;
    }

    private function namespaced(string $key): string
    {
        return self::PREFIX.$key;
    }

    /**
     * Strip the presence namespace AND any Redis client-level prefix the keyspace
     * scan echoes back, so callers always receive the bare logical key they
     * touched. Anything up to and including the presence namespace is removed.
     */
    private function stripNamespace(string $key): string
    {
        $position = strpos($key, self::PREFIX);

        if ($position === false) {
            return $key;
        }

        return substr($key, $position + strlen(self::PREFIX));
    }
}
