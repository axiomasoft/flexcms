<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

use InvalidArgumentException;

/**
 * Single authoritative Redis Dirty-Set key schema and shard hash router (Bug #19).
 */
final readonly class DirtySetKeySchema
{
    public function __construct(
        public int $shardCount = 16,
        public string $keyPrefix = 'outbox',
    ) {
        if ($this->shardCount < 1 || $this->keyPrefix === '') {
            throw new InvalidArgumentException('Invalid DirtySetKeySchema configuration.');
        }
    }

    public function shardFor(string $accountId): int
    {
        return ((int) sprintf('%u', crc32($accountId))) % $this->shardCount;
    }

    public function dirtyKey(int $shard): string
    {
        return sprintf('%s:dirty:{%d}', $this->keyPrefix, $shard);
    }

    public function inflightKey(int $shard): string
    {
        return sprintf('%s:inflight:{%d}', $this->keyPrefix, $shard);
    }

    public function inflightOwnersKey(int $shard): string
    {
        return sprintf('%s:inflight:owners:{%d}', $this->keyPrefix, $shard);
    }

    public function quarantineKey(int $shard): string
    {
        return sprintf('%s:quarantine:{%d}', $this->keyPrefix, $shard);
    }

    public function quarantineFailuresKey(int $shard): string
    {
        return sprintf('%s:quarantine:failures:{%d}', $this->keyPrefix, $shard);
    }

    public function claimCursorKey(int $shard): string
    {
        return sprintf('%s:claim:cursor:{%d}', $this->keyPrefix, $shard);
    }
}
