<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

use InvalidArgumentException;
use Redis;
use RuntimeException;

/**
 * ext-redis adapter enforcing bounded connect/read timeouts for non-blocking Dirty-Set hints
 * and Redis 7 Lua ZMPOP evaluation.
 */
final class PhpRedisDirtySetClient implements DirtySetRedisInterface
{
    private ?Redis $redis;

    /** @var array<string, string> script => sha1 */
    private array $loadedShas = [];

    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 6379,
        private readonly ?string $password = null,
        private readonly int $database = 0,
        private readonly float $defaultTimeoutSeconds = 1.0,
        ?Redis $connectedRedis = null,
    ) {
        if ($this->port < 1 || $this->port > 65535) {
            throw new InvalidArgumentException(sprintf('Invalid Redis port %d.', $this->port));
        }

        $this->redis = $connectedRedis;
    }

    public function zAddNx(string $key, int $score, string $member, int $budgetMs = 50): bool
    {
        $deadlineNs = (int) hrtime(true) + max(0, $budgetMs) * 1_000_000;
        $client = $this->connection($deadlineNs);
        $readTimeout = $client->getOption(Redis::OPT_READ_TIMEOUT);
        $maxRetries = $client->getOption(Redis::OPT_MAX_RETRIES);

        $failed = false;
        try {
            $client->setOption(Redis::OPT_MAX_RETRIES, 0);
            $client->setOption(Redis::OPT_READ_TIMEOUT, $this->remainingHintSeconds($deadlineNs));
            $res = $client->zAdd($key, ['NX'], (float) $score, $member);
            if ($res === false || ! is_numeric($res)) {
                $failed = true;
                throw new RuntimeException(sprintf('Redis ZADD NX failed on key "%s".', $key));
            }

            return (int) $res > 0;
        } catch (\Throwable $e) {
            $failed = true;
            throw $e;
        } finally {
            if ($failed) {
                try {
                    $client->close();
                } catch (\Throwable) {
                }
                if ($this->redis === $client) {
                    $this->redis = null;
                }
            } else {
                $client->setOption(Redis::OPT_READ_TIMEOUT, $readTimeout);
                $client->setOption(Redis::OPT_MAX_RETRIES, $maxRetries);
            }
        }
    }

    public function zAdd(string $key, int $score, string $member): bool
    {
        $res = $this->connection()->zAdd($key, (float) $score, $member);
        if ($res === false || ! is_numeric($res)) {
            throw new RuntimeException(sprintf('Redis ZADD failed on key "%s".', $key));
        }

        return (int) $res > 0;
    }

    public function zRem(string $key, string $member): int
    {
        $res = $this->connection()->zRem($key, $member);
        if ($res === false || ! is_numeric($res)) {
            throw new RuntimeException(sprintf('Redis ZREM failed on key "%s".', $key));
        }

        return $res;
    }

    public function zScore(string $key, string $member): ?int
    {
        $res = $this->connection()->zScore($key, $member);

        return is_numeric($res) ? (int) $res : null;
    }

    public function zCard(string $key): int
    {
        $res = $this->connection()->zCard($key);
        if ($res === false || ! is_numeric($res)) {
            throw new RuntimeException(sprintf('Redis ZCARD failed on key "%s".', $key));
        }

        return $res;
    }

    /**
     * @return array<string, int>
     */
    public function zRangeWithScores(string $key, int $start, int $stop): array
    {
        $res = $this->connection()->zRange($key, $start, $stop, ['withscores' => true]);
        if (! is_array($res)) {
            return [];
        }

        $out = [];
        foreach ($res as $member => $score) {
            if (is_numeric($score)) {
                $out[(string) $member] = (int) $score;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string|int>  $args
     */
    public function evalLua(string $script, array $keys, array $args): mixed
    {
        $allArgs = array_merge($keys, array_map(static fn (string|int $v): string => (string) $v, $args));
        $numKeys = count($keys);
        $client = $this->connection();
        $sha = $this->loadedShas[$script] ??= sha1($script);

        $client->clearLastError();
        $err = null;
        $res = false;
        try {
            $res = $client->evalsha($sha, $allArgs, $numKeys);
            $err = $client->getLastError();
        } catch (\Throwable $failure) {
            if (! str_contains($failure->getMessage(), 'NOSCRIPT')) {
                throw $failure;
            }
            $err = $failure->getMessage();
        }

        if (is_string($err) && str_contains($err, 'NOSCRIPT')) {
            $client->clearLastError();
            $loaded = $client->script('load', $script);
            if (! is_string($loaded) || $loaded === '') {
                $lastErr = $client->getLastError();
                $loadErr = is_string($lastErr) && $lastErr !== '' ? $lastErr : 'unknown SCRIPT LOAD error';
                $client->clearLastError();
                throw new RuntimeException('Redis SCRIPT LOAD failed: '.$loadErr);
            }
            $this->loadedShas[$script] = $loaded;
            $client->clearLastError();
            $res = $client->evalsha($loaded, $allArgs, $numKeys);
            $err = $client->getLastError();
        }

        if (is_string($err) && $err !== '') {
            $client->clearLastError();
            throw new RuntimeException(sprintf('Redis Lua evalSha error: %s', $err));
        }

        return $res;
    }

    public function hIncrBy(string $key, string $field, int $increment): int
    {
        $res = $this->connection()->hIncrBy($key, $field, $increment);
        if ($res === false || ! is_numeric($res)) {
            throw new RuntimeException(sprintf('Redis HINCRBY failed on key "%s".', $key));
        }

        return $res;
    }

    public function hDel(string $key, string $field): int
    {
        $res = $this->connection()->hDel($key, $field);
        if ($res === false || ! is_numeric($res)) {
            throw new RuntimeException(sprintf('Redis HDEL failed on key "%s".', $key));
        }

        return $res;
    }

    private function connection(?int $deadlineNs = null): Redis
    {
        if ($this->redis !== null && $this->redis->isConnected()) {
            return $this->redis;
        }

        $redis = new Redis;
        if ($deadlineNs !== null) {
            $maxRetries = $redis->getOption(Redis::OPT_MAX_RETRIES);
            $redis->setOption(Redis::OPT_MAX_RETRIES, 0);
        }
        $timeout = $this->remainingHintSeconds($deadlineNs);
        if (! $redis->connect($this->host, $this->port, $timeout, null, 0, $timeout)) {
            throw new RuntimeException(sprintf('Unable to connect to Redis at %s:%d.', $this->host, $this->port));
        }

        if ($this->password !== null && $this->password !== '') {
            $redis->setOption(Redis::OPT_READ_TIMEOUT, $this->remainingHintSeconds($deadlineNs));
            if ($redis->auth($this->password) !== true) {
                throw new RuntimeException('Redis authentication failed.');
            }
        }

        if ($this->database !== 0) {
            $redis->setOption(Redis::OPT_READ_TIMEOUT, $this->remainingHintSeconds($deadlineNs));
            if ($redis->select($this->database) !== true) {
                throw new RuntimeException(sprintf('Unable to select Redis database %d.', $this->database));
            }
        }

        if ($deadlineNs !== null) {
            $redis->setOption(Redis::OPT_MAX_RETRIES, $maxRetries);
            $redis->setOption(Redis::OPT_READ_TIMEOUT, $this->defaultTimeoutSeconds);
        }
        $this->redis = $redis;

        return $this->redis;
    }

    private function remainingHintSeconds(?int $deadlineNs): float
    {
        if ($deadlineNs === null) {
            return $this->defaultTimeoutSeconds;
        }

        $remainingNs = $deadlineNs - hrtime(true);
        if ($remainingNs < 1_000) {
            throw new RuntimeException('Redis hint deadline expired.');
        }

        return $remainingNs / 1_000_000_000;
    }
}
