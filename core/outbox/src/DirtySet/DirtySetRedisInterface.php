<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

/**
 * Minimal Redis 7 sorted-set and Lua script boundary for sharded Dirty-Set orchestration.
 */
interface DirtySetRedisInterface
{
    public function zAddNx(string $key, int $score, string $member, int $budgetMs = 50): bool;

    public function zAdd(string $key, int $score, string $member): bool;

    public function zRem(string $key, string $member): int;

    public function zScore(string $key, string $member): ?int;

    public function zCard(string $key): int;

    /**
     * @return array<string, int> member => score
     */
    public function zRangeWithScores(string $key, int $start, int $stop): array;

    /**
     * @param  list<string>  $keys
     * @param  list<string|int>  $args
     */
    public function evalLua(string $script, array $keys, array $args): mixed;

    public function hIncrBy(string $key, string $field, int $increment): int;

    public function hDel(string $key, string $field): int;
}
