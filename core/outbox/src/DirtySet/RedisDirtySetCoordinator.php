<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

use Closure;
use FlexCMS\Outbox\Contracts\DirtySetSignalInterface;
use InvalidArgumentException;

/**
 * Sharded Redis 7 Dirty-Set ZSET coordinator using:
 * - ZADD NX (`outbox:dirty:{shard}` scored by occurred_at_ms, never shifting existing scores).
 * - Atomic Lua ZMPOP claim moving accounts into a 30 s inflight lease ZSET.
 * - Expired inflight lease & expired quarantine promotion inside Lua claim.
 * - Fair tail requeue (`max(now + tailDelay, maxDirtyScore + 1)`) for noisy tenants.
 */
final readonly class RedisDirtySetCoordinator implements DirtySetSignalInterface
{
    public const int DEFAULT_SHARD_COUNT = 16;

    public const int DEFAULT_INFLIGHT_TTL_MS = 30_000;

    public const int DEFAULT_TAIL_DELAY_MS = 50;

    private const string CLAIM_LUA_SCRIPT = <<<'LUA'
-- claim_next_v3: fair rotating-cursor scan + lazy quarantine pruning (eliminates >512 starvation)
local nowMs = tonumber(ARGV[1])
local inflightTtlMs = tonumber(ARGV[2])
local maxPromote = tonumber(ARGV[3])

-- 1. Promote expired inflight leases
local expiredInflight = redis.call('ZRANGEBYSCORE', KEYS[2], '-inf', nowMs, 'LIMIT', 0, maxPromote)
for _, member in ipairs(expiredInflight) do
    redis.call('ZREM', KEYS[2], member)
    redis.call('HDEL', KEYS[4], member)
    local qScore = redis.call('ZSCORE', KEYS[3], member)
    if not qScore or tonumber(qScore) <= nowMs then
        if qScore then
            redis.call('ZREM', KEYS[3], member)
        end
        redis.call('ZADD', KEYS[1], 'NX', nowMs, member)
    end
end

-- 2. Promote expired quarantines
local releasedQuarantine = redis.call('ZRANGEBYSCORE', KEYS[3], '-inf', nowMs, 'LIMIT', 0, maxPromote)
for _, member in ipairs(releasedQuarantine) do
    redis.call('ZREM', KEYS[3], member)
    redis.call('ZADD', KEYS[1], 'NX', nowMs, member)
end

-- 3. Fair rotating-cursor scan + lazy quarantine pruning
local total = redis.call('ZCARD', KEYS[1])
if total == 0 then
    redis.call('DEL', KEYS[5])
    return false
end

local startOffset = tonumber(redis.call('GET', KEYS[5]) or '0')
if not startOffset or startOffset < 0 or startOffset >= total then
    startOffset = 0
end

local claim = false
local pageSize = 64
local maxScan = 512
local scanned = 0
local offset = startOffset
local wrapped = false
local wrapEnd = startOffset

while scanned < maxScan and not claim do
    local count = pageSize
    if wrapped then
        local left = wrapEnd - offset
        if left <= 0 then
            break
        end
        if left < count then
            count = left
        end
    end

    local page = redis.call('ZRANGE', KEYS[1], offset, offset + count - 1, 'WITHSCORES')
    if #page == 0 then
        if not wrapped and startOffset > 0 then
            wrapped = true
            offset = 0
        else
            offset = 0
            break
        end
    else
        local visited = 0
        local removedFromDirty = 0
        for i = 1, #page, 2 do
            local member = page[i]
            local dirtyScore = page[i + 1]
            visited = visited + 1
            scanned = scanned + 1

            local quarantine = redis.call('ZSCORE', KEYS[3], member)
            if quarantine and tonumber(quarantine) > nowMs then
                redis.call('ZREM', KEYS[1], member)
                removedFromDirty = removedFromDirty + 1
            else
                local lease = redis.call('ZSCORE', KEYS[2], member)
                if not (lease and tonumber(lease) > nowMs) then
                    local expiresAt = nowMs + inflightTtlMs
                    redis.call('ZREM', KEYS[1], member)
                    redis.call('ZREM', KEYS[3], member)
                    redis.call('ZADD', KEYS[2], expiresAt, member)
                    redis.call('HSET', KEYS[4], member, ARGV[4])
                    removedFromDirty = removedFromDirty + 1
                    claim = {member, tostring(dirtyScore), tostring(expiresAt)}
                    break
                end
            end
        end

        offset = offset + visited - removedFromDirty
        if wrapped then
            wrapEnd = wrapEnd - removedFromDirty
        end

        if not claim then
            if visited < count then
                if not wrapped and startOffset > 0 then
                    wrapped = true
                    offset = 0
                else
                    if not wrapped then
                        offset = 0
                    end
                    break
                end
            elseif wrapped and offset >= wrapEnd then
                break
            end
        end
    end
end

local remaining = redis.call('ZCARD', KEYS[1])
if remaining == 0 or offset == 0 or offset >= remaining then
    redis.call('DEL', KEYS[5])
else
    redis.call('SET', KEYS[5], tostring(offset), 'PX', 60000)
end

return claim
LUA;

    private const string SETTLE_LUA_SCRIPT = <<<'LUA'
local member = ARGV[1]
local nowMs = tonumber(ARGV[2])
local lease = redis.call('ZSCORE', KEYS[2], member)
if not lease or tonumber(lease) <= nowMs or redis.call('HGET', KEYS[3], member) ~= ARGV[3] then
    return false
end

local nextScore = 0
if ARGV[4] then
    local tail = redis.call('ZRANGE', KEYS[1], -1, -1, 'WITHSCORES')
    nextScore = math.max(nowMs + tonumber(ARGV[4]), (tonumber(tail[2]) or 0) + 1)
    redis.call('ZADD', KEYS[1], nextScore, member)
end

redis.call('ZREM', KEYS[2], member)
redis.call('HDEL', KEYS[3], member)
redis.call('HDEL', KEYS[4], member)
return tostring(nextScore)
LUA;

    private DirtySetKeySchema $keys;

    /**
     * @param  (Closure(): int)|null  $nowMs
     */
    public function __construct(
        private DirtySetRedisInterface $redis,
        private int $shardCount = self::DEFAULT_SHARD_COUNT,
        private string $keyPrefix = 'outbox',
        private int $inflightTtlMs = self::DEFAULT_INFLIGHT_TTL_MS,
        private ?Closure $nowMs = null,
    ) {
        if ($this->shardCount < 1 || $this->keyPrefix === '' || $this->inflightTtlMs < 1) {
            throw new InvalidArgumentException('Invalid RedisDirtySetCoordinator configuration.');
        }

        $this->keys = new DirtySetKeySchema($this->shardCount, $this->keyPrefix);
    }

    public function keySchema(): DirtySetKeySchema
    {
        return $this->keys;
    }

    public function shardCount(): int
    {
        return $this->keys->shardCount;
    }

    public function shardFor(string $accountId): int
    {
        return $this->keys->shardFor($accountId);
    }

    public function dirtyKey(int $shard): string
    {
        return $this->keys->dirtyKey($shard);
    }

    public function inflightKey(int $shard): string
    {
        return $this->keys->inflightKey($shard);
    }

    public function inflightOwnersKey(int $shard): string
    {
        return $this->keys->inflightOwnersKey($shard);
    }

    public function quarantineKey(int $shard): string
    {
        return $this->keys->quarantineKey($shard);
    }

    public function claimCursorKey(int $shard): string
    {
        return $this->keys->claimCursorKey($shard);
    }

    public function signal(string $accountId, int $occurredAtMs, int $budgetMs = 50): bool
    {
        if ($accountId === '') {
            throw new InvalidArgumentException('Account identifier cannot be empty.');
        }

        $shard = $this->keys->shardFor($accountId);

        return $this->redis->zAddNx($this->keys->dirtyKey($shard), $occurredAtMs, $accountId, $budgetMs);
    }

    public function claimNext(int $shard, ?int $nowMs = null, int $maxPromote = 64): ?DirtySetClaim
    {
        if ($shard < 0 || $shard >= $this->shardCount) {
            throw new InvalidArgumentException(sprintf('Shard index %d out of range [0, %d].', $shard, $this->shardCount - 1));
        }

        $now = $nowMs ?? $this->currentMs();
        $token = bin2hex(random_bytes(16));
        $res = $this->redis->evalLua(
            self::CLAIM_LUA_SCRIPT,
            [
                $this->keys->dirtyKey($shard),
                $this->keys->inflightKey($shard),
                $this->keys->quarantineKey($shard),
                $this->keys->inflightOwnersKey($shard),
                $this->keys->claimCursorKey($shard),
            ],
            [$now, $this->inflightTtlMs, max(1, $maxPromote), $token],
        );

        if (! is_array($res) || count($res) < 3) {
            return null;
        }

        return new DirtySetClaim(
            shard: $shard,
            accountId: (string) $res[0],
            dirtyScoreMs: (int) $res[1],
            inflightExpiresAtMs: (int) $res[2],
            token: $token,
        );
    }

    public function claimAcrossShards(int $startShard = 0, ?int $nowMs = null): ?DirtySetClaim
    {
        $now = $nowMs ?? $this->currentMs();
        $start = (($startShard % $this->shardCount) + $this->shardCount) % $this->shardCount;

        for ($offset = 0; $offset < $this->shardCount; $offset++) {
            $shard = ($start + $offset) % $this->shardCount;
            $claim = $this->claimNext($shard, $now);
            if ($claim !== null) {
                return $claim;
            }
        }

        return null;
    }

    public function complete(DirtySetClaim $claim, ?int $nowMs = null): bool
    {
        return $this->settle($claim, $nowMs) !== null;
    }

    public function requeueTail(DirtySetClaim $claim, int $tailDelayMs = self::DEFAULT_TAIL_DELAY_MS, ?int $nowMs = null): ?int
    {
        return $this->settle($claim, $nowMs, max(0, $tailDelayMs));
    }

    private function settle(DirtySetClaim $claim, ?int $nowMs, ?int $tailDelayMs = null): ?int
    {
        $shard = $claim->shard;
        $args = [$claim->accountId, $nowMs ?? $this->currentMs(), $claim->token];
        if ($tailDelayMs !== null) {
            $args[] = $tailDelayMs;
        }

        $res = $this->redis->evalLua(
            self::SETTLE_LUA_SCRIPT,
            [
                $this->keys->dirtyKey($shard),
                $this->keys->inflightKey($shard),
                $this->keys->inflightOwnersKey($shard),
                $this->keys->quarantineFailuresKey($shard),
            ],
            $args,
        );

        return is_numeric($res) ? (int) $res : null;
    }

    public function dirtyScore(string $accountId): ?int
    {
        return $this->redis->zScore($this->dirtyKey($this->shardFor($accountId)), $accountId);
    }

    public function inflightScore(string $accountId): ?int
    {
        return $this->redis->zScore($this->inflightKey($this->shardFor($accountId)), $accountId);
    }

    private function currentMs(): int
    {
        if ($this->nowMs !== null) {
            return ($this->nowMs)();
        }

        return (int) floor(microtime(true) * 1000);
    }
}
