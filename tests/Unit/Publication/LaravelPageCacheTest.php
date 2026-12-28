<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use CoreX\Context\Data\PhysicalBinding;
use FlexCMS\Publication\Cache\LaravelPageCache;
use FlexCMS\Sites\SiteScope;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LaravelPageCache::class)]
final class LaravelPageCacheTest extends TestCase
{
    public function test_generation_keyed_put_get_has_keys_and_clear(): void
    {
        $repo = new Repository(new ArrayStore);
        $cache = new LaravelPageCache($repo, ttlSeconds: 600);
        $scope = $this->scope('site-a', str_repeat('a', 64));

        $key = LaravelPageCache::buildKey($scope, generation: 1, path: '/about', locale: 'ru');
        self::assertFalse($cache->has($key));
        self::assertNull($cache->get($key));

        $payload = ['html' => '<h1>About</h1>', 'etag' => 'W/"g1"'];
        $cache->put($key, $payload);

        self::assertTrue($cache->has($key));
        self::assertSame($payload, $cache->get($key));
        self::assertSame([$key], $cache->keys());

        $cache->clear();
        self::assertFalse($cache->has($key));
        self::assertSame([], $cache->keys());
    }

    public function test_keys_are_isolated_across_generation_site_epoch_locale_and_channel(): void
    {
        $siteA = $this->scope('site-a', str_repeat('a', 64), ['channel' => 'web']);
        $siteB = $this->scope('site-b', str_repeat('a', 64), ['channel' => 'web']);
        $siteAEpoch2 = $this->scope('site-a', str_repeat('b', 64), ['channel' => 'web']);
        $siteAMobile = $this->scope('site-a', str_repeat('a', 64), ['channel' => 'mobile']);

        $base = LaravelPageCache::buildKey($siteA, 1, '/', 'ru');
        self::assertSame($base, LaravelPageCache::buildKey($siteA, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteA, 2, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteB, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteAEpoch2, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteA, 1, '/', 'en'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteAMobile, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteA, 1, '/', 'ru', 'json'));
    }

    public function test_switch_generation_advances_active_pointer_without_touching_other_sites(): void
    {
        $repo = new Repository(new ArrayStore);
        $cache = new LaravelPageCache($repo, ttlSeconds: 600);
        $siteA = $this->scope('site-a', str_repeat('a', 64));
        $siteB = $this->scope('site-b', str_repeat('a', 64));

        self::assertNull($cache->activeGeneration($siteA));
        self::assertNull($cache->activeGeneration($siteB));

        $cache->switchGeneration($siteA, 4);
        $cache->switchGeneration($siteB, 9);

        self::assertSame(4, $cache->activeGeneration($siteA));
        self::assertSame(9, $cache->activeGeneration($siteB));

        $cache->switchGeneration($siteA, 5);
        self::assertSame(5, $cache->activeGeneration($siteA));
        self::assertSame(9, $cache->activeGeneration($siteB));
    }

    /** @param array<string, mixed>|null $channel */
    private function scope(string $siteId, string $epoch, ?array $channel = null): SiteScope
    {
        $binding = new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', $epoch);

        return new SiteScope(
            installationId: 'inst-1',
            accountId: 'acc-1',
            workspaceId: null,
            siteId: $siteId,
            locale: 'ru',
            physical: $binding,
            version: 1,
            channel: $channel,
        );
    }
}
