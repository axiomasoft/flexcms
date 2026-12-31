<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use Flex\Kernel\Retry\EqualJitterBackoff;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EqualJitterBackoffTest extends TestCase
{
    public function test_delay_ms_stays_within_equal_jitter_bounds_and_caps_overflow(): void
    {
        $minPicker = static fn (int $min, int $max): int => $min;
        $maxPicker = static fn (int $min, int $max): int => $max;

        // Attempt 1: B = 2000 -> [1000, 2000]
        self::assertSame(1_000, EqualJitterBackoff::delayMs(1, 2_000, 60_000, $minPicker));
        self::assertSame(2_000, EqualJitterBackoff::delayMs(1, 2_000, 60_000, $maxPicker));

        // Attempt 4: B = 16000 -> [8000, 16000]
        self::assertSame(8_000, EqualJitterBackoff::delayMs(4, 2_000, 60_000, $minPicker));
        self::assertSame(16_000, EqualJitterBackoff::delayMs(4, 2_000, 60_000, $maxPicker));

        // Huge attempt never overflows and stays capped at capMs.
        self::assertSame(30_000, EqualJitterBackoff::delayMs(500, 2_000, 60_000, $minPicker));
        self::assertSame(60_000, EqualJitterBackoff::delayMs(500, 2_000, 60_000, $maxPicker));

        // delaySeconds rounds up to at least 1s for positive ms and returns 0 for 0.
        self::assertSame(0, EqualJitterBackoff::delaySeconds(1, 0, 1_000, $maxPicker));
        self::assertSame(1, EqualJitterBackoff::delaySeconds(1, 250, 1_000, $minPicker));
        self::assertSame(2, EqualJitterBackoff::delaySeconds(1, 2_000, 10_000, $maxPicker));
    }

    public function test_invalid_arguments_throw(): void
    {
        $this->expectException(InvalidArgumentException::class);
        EqualJitterBackoff::delayMs(0, 1_000, 2_000);
    }
}
