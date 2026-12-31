<?php

declare(strict_types=1);

namespace Flex\Outbox\Consumer;

use Closure;
use Flex\Kernel\Retry\EqualJitterBackoff as KernelEqualJitterBackoff;

/**
 * Pure integer-arithmetic Equal Jitter backoff calculator over [B/2, B].
 *
 * Delegates to `Flex\Kernel\Retry\EqualJitterBackoff`.
 */
final class EqualJitterBackoff
{
    public const int DEFAULT_BASE_MS = KernelEqualJitterBackoff::DEFAULT_BASE_MS;

    public const int DEFAULT_CAP_MS = KernelEqualJitterBackoff::DEFAULT_CAP_MS;

    public const int OUT_OF_ORDER_BASE_MS = KernelEqualJitterBackoff::OUT_OF_ORDER_BASE_MS;

    public const int OUT_OF_ORDER_CAP_MS = KernelEqualJitterBackoff::OUT_OF_ORDER_CAP_MS;

    public const int QUARANTINE_BASE_MS = KernelEqualJitterBackoff::QUARANTINE_BASE_MS;

    public const int QUARANTINE_CAP_MS = KernelEqualJitterBackoff::QUARANTINE_CAP_MS;

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function delayMs(int $attempt, int $baseMs, int $capMs, ?Closure $randomInt = null): int
    {
        return KernelEqualJitterBackoff::delayMs($attempt, $baseMs, $capMs, $randomInt);
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function delaySeconds(int $attempt, int $baseMs, int $capMs, ?Closure $randomInt = null): int
    {
        return KernelEqualJitterBackoff::delaySeconds($attempt, $baseMs, $capMs, $randomInt);
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function forDeliveryRetry(int $attempt, ?Closure $randomInt = null): int
    {
        return KernelEqualJitterBackoff::forDeliveryRetry($attempt, $randomInt);
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function forOutOfOrderDeferral(int $deferralCount, ?Closure $randomInt = null): int
    {
        return KernelEqualJitterBackoff::forOutOfOrderDeferral($deferralCount, $randomInt);
    }

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public static function forQuarantine(int $failureCount, ?Closure $randomInt = null): int
    {
        return KernelEqualJitterBackoff::forQuarantine($failureCount, $randomInt);
    }
}
