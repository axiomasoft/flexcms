<?php

declare(strict_types=1);

namespace Flex\Kernel\Retry;

use Closure;
use InvalidArgumentException;

/**
 * Pure integer-arithmetic Equal Jitter backoff calculator over [floor(B/2), B].
 *
 * Pure PHP, zero framework dependencies.
 */
final class EqualJitterBackoff
{
    public const int DEFAULT_BASE_MS = 2_000;

    public const int DEFAULT_CAP_MS = 3_600_000;

    public const int OUT_OF_ORDER_BASE_MS = 250;

    public const int OUT_OF_ORDER_CAP_MS = 15_000;

    public const int QUARANTINE_BASE_MS = 5_000;

    public const int QUARANTINE_CAP_MS = 300_000;

    /**
     * Computes a jittered delay in milliseconds strictly within [floor(B/2), B]
     * where B = min($capMs, $baseMs * 2^(attempt - 1)).
     *
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function delayMs(int $attempt, int $baseMs, int $capMs, ?Closure $randomInt = null): int
    {
        if ($attempt < 1) {
            throw new InvalidArgumentException('Backoff attempt must be >= 1.');
        }
        if ($baseMs < 0 || $capMs < 0 || $capMs < $baseMs) {
            throw new InvalidArgumentException('Backoff baseMs and capMs must be non-negative with capMs >= baseMs.');
        }

        if ($capMs === 0 || $baseMs === 0) {
            return 0;
        }

        $shift = min($attempt - 1, 30);
        $multiplier = 1 << $shift;
        $rawBound = $baseMs <= intdiv($capMs, $multiplier) ? $baseMs * $multiplier : $capMs;
        $bound = min($capMs, $rawBound);
        $half = intdiv($bound, 2);

        if ($bound <= $half) {
            return $bound;
        }

        $rand = $randomInt ?? static fn (int $min, int $max): int => random_int($min, $max);
        $picked = $rand($half, $bound);

        return max($half, min($bound, $picked));
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function delaySeconds(int $attempt, int $baseMs, int $capMs, ?Closure $randomInt = null): int
    {
        $ms = self::delayMs($attempt, $baseMs, $capMs, $randomInt);
        if ($ms === 0) {
            return 0;
        }

        return max(1, intdiv($ms + 999, 1000));
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function forDeliveryRetry(int $attempt, ?Closure $randomInt = null): int
    {
        return self::delayMs($attempt, self::DEFAULT_BASE_MS, self::DEFAULT_CAP_MS, $randomInt);
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function forOutOfOrderDeferral(int $deferralCount, ?Closure $randomInt = null): int
    {
        return self::delayMs($deferralCount, self::OUT_OF_ORDER_BASE_MS, self::OUT_OF_ORDER_CAP_MS, $randomInt);
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function forQuarantine(int $failureCount, ?Closure $randomInt = null): int
    {
        return self::delayMs($failureCount, self::QUARANTINE_BASE_MS, self::QUARANTINE_CAP_MS, $randomInt);
    }
}
