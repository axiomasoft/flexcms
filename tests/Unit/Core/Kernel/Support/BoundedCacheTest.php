<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel\Support;

use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Support\BoundedCache;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BoundedCacheTest extends TestCase
{
    public function test_lru_eviction_touch_forget_and_reset(): void
    {
        /** @var BoundedCache<string, int> $cache */
        $cache = new BoundedCache(maxEntries: 3);
        self::assertInstanceOf(Resettable::class, $cache);
        self::assertSame(3, $cache->maxEntries());

        $cache->put('a', 1);
        $cache->put('b', 2);
        $cache->put('c', 3);

        // Touch 'a' so 'b' becomes least-recently-used.
        self::assertSame(1, $cache->get('a'));
        $cache->put('d', 4);

        self::assertFalse($cache->has('b'));
        self::assertSame(['c', 'a', 'd'], $cache->keys());
        self::assertSame(3, $cache->count());

        $cache->forget('c');
        self::assertSame(2, $cache->count());

        $cache->reset();
        self::assertSame(0, $cache->count());
        self::assertSame([], $cache->keys());
    }

    public function test_rejects_non_positive_capacity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BoundedCache(0);
    }
}
