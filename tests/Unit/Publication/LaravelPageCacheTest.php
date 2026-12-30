<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Publication\Cache\LaravelPageCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[CoversClass(LaravelPageCache::class)]
final class LaravelPageCacheTest extends TestCase
{
    public function test_release_keyed_put_get_has_keys_and_clear(): void
    {
        $repo = new Repository(new ArrayStore);
        $cache = new LaravelPageCache($repo, ttlSeconds: 600);
        $scope = $this->scope('site-a', str_repeat('a', 64));

        $key = LaravelPageCache::buildKey($scope, releaseNo: 1, path: '/about', locale: 'ru');
        self::assertFalse($cache->has($key));
        self::assertNull($cache->get($key));

        $payload = ['html' => '<h1>About</h1>', 'etag' => 'W/"r1"'];
        $cache->put($key, $payload);

        self::assertTrue($cache->has($key));
        self::assertSame($payload, $cache->get($key));
        self::assertSame([$key], $cache->keys());

        $cache->clear();
        self::assertFalse($cache->has($key));
        self::assertSame([], $cache->keys());
    }

    public function test_keys_are_isolated_across_release_site_epoch_locale_and_channel(): void
    {
        $siteA = $this->scope('site-a', str_repeat('a', 64), 'web');
        $siteB = $this->scope('site-b', str_repeat('a', 64), 'web');
        $siteAEpoch2 = $this->scope('site-a', str_repeat('b', 64), 'web');
        $siteAMobile = $this->scope('site-a', str_repeat('a', 64), 'mobile');

        $base = LaravelPageCache::buildKey($siteA, 1, '/', 'ru');
        self::assertSame($base, LaravelPageCache::buildKey($siteA, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteA, 2, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteB, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteAEpoch2, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteA, 1, '/', 'en'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteAMobile, 1, '/', 'ru'));
        self::assertNotSame($base, LaravelPageCache::buildKey($siteA, 1, '/', 'ru', 'json'));
    }

    public function test_switch_release_advances_active_pointer_without_touching_other_sites(): void
    {
        $repo = new Repository(new ArrayStore);
        $cache = new LaravelPageCache($repo, ttlSeconds: 600);
        $siteA = $this->scope('site-a', str_repeat('a', 64));
        $siteB = $this->scope('site-b', str_repeat('a', 64));

        self::assertNull($cache->activeRelease($siteA));
        self::assertNull($cache->activeRelease($siteB));

        $cache->switchRelease($siteA, 4);
        $cache->switchRelease($siteB, 9);

        self::assertSame(4, $cache->activeRelease($siteA));
        self::assertSame(9, $cache->activeRelease($siteB));

        $cache->switchRelease($siteA, 5);
        self::assertSame(5, $cache->activeRelease($siteA));
        self::assertSame(9, $cache->activeRelease($siteB));
    }

    private function scope(string $siteId, string $epoch, string $channel = 'web'): ExecutionContext
    {
        return new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', $siteId),
            locale: 'ru',
            channel: $channel,
            restoreEpoch: $epoch,
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }
}
