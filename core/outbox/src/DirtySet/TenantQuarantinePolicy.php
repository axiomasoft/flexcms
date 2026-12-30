<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

use Closure;
use FlexCMS\Outbox\Consumer\EqualJitterBackoff;
use InvalidArgumentException;

/**
 * Quarantines broken/poisoned tenant accounts into `outbox:quarantine:{shard}` with Equal Jitter
 * exponential backoff up to 300 seconds and pairs with EX_TEMPFAIL exit(75) worker respawn.
 */
final readonly class TenantQuarantinePolicy
{
    public const int EXIT_TEMPFAIL = 75;

    public const int DEFAULT_BASE_MS = 5_000;

    public const int MAX_QUARANTINE_MS = 300_000;

    private const string QUARANTINE_LUA_SCRIPT = <<<'LUA'
local member = ARGV[1]
local nowMs = tonumber(ARGV[2])
local lease = redis.call('ZSCORE', KEYS[2], member)
if not lease or tonumber(lease) <= nowMs or redis.call('HGET', KEYS[3], member) ~= ARGV[3] then
    return false
end

local failures = redis.call('HINCRBY', KEYS[5], member, 1)
local delay = tonumber(ARGV[3 + math.min(failures, #ARGV - 3)])
local releaseAt = nowMs + delay
redis.call('ZADD', KEYS[4], releaseAt, member)
redis.call('ZREM', KEYS[1], member)
redis.call('ZREM', KEYS[2], member)
redis.call('HDEL', KEYS[3], member)
return tostring(releaseAt)
LUA;

    private DirtySetKeySchema $keys;

    /**
     * @param  (Closure(): int)|null  $nowMs
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public function __construct(
        private DirtySetRedisInterface $redis,
        private int $shardCount = 16,
        private string $keyPrefix = 'outbox',
        private int $baseMs = self::DEFAULT_BASE_MS,
        private int $capMs = self::MAX_QUARANTINE_MS,
        private ?Closure $nowMs = null,
        private ?Closure $randomInt = null,
    ) {
        if ($this->shardCount < 1 || $this->keyPrefix === '' || $this->baseMs < 1 || $this->capMs < $this->baseMs) {
            throw new InvalidArgumentException('Invalid TenantQuarantinePolicy configuration.');
        }

        $this->keys = new DirtySetKeySchema($this->shardCount, $this->keyPrefix);
    }

    public function keySchema(): DirtySetKeySchema
    {
        return $this->keys;
    }

    public function shardFor(string $accountId): int
    {
        return $this->keys->shardFor($accountId);
    }

    public function quarantineKey(int $shard): string
    {
        return $this->keys->quarantineKey($shard);
    }

    public function failureHashKey(int $shard): string
    {
        return $this->keys->quarantineFailuresKey($shard);
    }

    public function dirtyKey(int $shard): string
    {
        return $this->keys->dirtyKey($shard);
    }

    public function inflightKey(int $shard): string
    {
        return $this->keys->inflightKey($shard);
    }

    public function delayMs(int $failureCount): int
    {
        return EqualJitterBackoff::delayMs($failureCount, $this->baseMs, $this->capMs, $this->randomInt);
    }

    public function quarantine(DirtySetClaim $claim, ?int $nowMs = null): ?int
    {
        $shard = $claim->shard;
        $args = [$claim->accountId, $nowMs ?? $this->currentMs(), $claim->token];
        // Supply a jittered delay for each backoff band. Redis chooses the band under the claim fence.
        $capMultiplier = intdiv($this->capMs - 1, $this->baseMs);
        for ($attempt = 1; $attempt <= 31; $attempt++) {
            $args[] = $this->delayMs($attempt);
            if ((1 << ($attempt - 1)) > $capMultiplier) {
                break;
            }
        }

        $res = $this->redis->evalLua(
            self::QUARANTINE_LUA_SCRIPT,
            [
                $this->keys->dirtyKey($shard),
                $this->keys->inflightKey($shard),
                $this->keys->inflightOwnersKey($shard),
                $this->keys->quarantineKey($shard),
                $this->keys->quarantineFailuresKey($shard),
            ],
            $args,
        );

        return is_numeric($res) ? (int) $res : null;
    }

    public function isQuarantined(string $accountId, ?int $nowMs = null): bool
    {
        $shard = $this->shardFor($accountId);
        $score = $this->redis->zScore($this->quarantineKey($shard), $accountId);
        if ($score === null) {
            return false;
        }

        return $score > ($nowMs ?? $this->currentMs());
    }

    public function quarantineUntilMs(string $accountId): ?int
    {
        $shard = $this->shardFor($accountId);

        return $this->redis->zScore($this->quarantineKey($shard), $accountId);
    }

    private function currentMs(): int
    {
        if ($this->nowMs !== null) {
            return ($this->nowMs)();
        }

        return (int) floor(microtime(true) * 1000);
    }
}
