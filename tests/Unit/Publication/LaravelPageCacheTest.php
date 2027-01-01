<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use ErrorException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Exceptions\PageCacheWriteFailed;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[CoversClass(LaravelPageCache::class)]
final class LaravelPageCacheTest extends TestCase
{
    public function test_release_keyed_put_get_and_expiry(): void
    {
        $repo = new Repository(new ArrayStore);
        $cache = new LaravelPageCache($repo, ttlSeconds: 600);
        $scope = $this->scope('site-a', str_repeat('a', 64));

        $key = PageRequest::buildKey($scope, releaseNo: 1, path: '/about', locale: 'ru');
        self::assertFalse($cache->has($key));
        self::assertNull($cache->get($key));

        $payload = ['html' => '<h1>About</h1>', 'etag' => 'W/"r1"'];
        $cache->put($key, $payload);

        self::assertTrue($cache->has($key));
        self::assertSame($payload, $cache->get($key));
        self::assertFalse($cache->has($key.'.other'));
        Carbon::withTestNow(now()->addSeconds(601), static function () use ($cache, $key): void {
            self::assertNull($cache->get($key));
        });
    }

    public function test_keys_are_isolated_across_release_site_epoch_locale_and_channel(): void
    {
        $siteA = $this->scope('site-a', str_repeat('a', 64), 'web');
        $siteB = $this->scope('site-b', str_repeat('a', 64), 'web');
        $siteAEpoch2 = $this->scope('site-a', str_repeat('b', 64), 'web');
        $siteAMobile = $this->scope('site-a', str_repeat('a', 64), 'mobile');

        $base = PageRequest::buildKey($siteA, 1, '/', 'ru');
        self::assertSame($base, PageRequest::buildKey($siteA, 1, '/', 'ru'));
        self::assertNotSame($base, PageRequest::buildKey($siteA, 2, '/', 'ru'));
        self::assertNotSame($base, PageRequest::buildKey($siteB, 1, '/', 'ru'));
        self::assertNotSame($base, PageRequest::buildKey($siteAEpoch2, 1, '/', 'ru'));
        self::assertNotSame($base, PageRequest::buildKey($siteA, 1, '/', 'en'));
        self::assertNotSame($base, PageRequest::buildKey($siteAMobile, 1, '/', 'ru'));
        self::assertNotSame($base, PageRequest::buildKey($siteA, 1, '/', 'ru', 'json'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_file_cache_reports_its_own_write_failure_to_the_caller(bool $omitPath): void
    {
        $repository = new Repository(new FileStore(new Filesystem, __FILE__));
        $this->expectException(PageCacheWriteFailed::class);
        $this->writeWithWarningsAsExceptions($repository, $omitPath);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_file_cache_does_not_swallow_a_listener_writing_an_unrelated_file(bool $omitPath): void
    {
        $repository = new Repository(new FileStore(new Filesystem, __FILE__));
        $events = new Dispatcher;
        $listener = new Repository(new FileStore(new Filesystem, __FILE__));
        $events->listen(WritingKey::class, static fn (): bool => $listener->put('unrelated', 'data', 30));
        $repository->setEventDispatcher($events);

        $this->expectException(ErrorException::class);
        $this->writeWithWarningsAsExceptions($repository, $omitPath);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_file_cache_propagates_a_listener_warning_even_for_the_same_path(bool $omitPath): void
    {
        $store = new FileStore(new Filesystem, __FILE__);
        $repository = new Repository($store);
        $events = new Dispatcher;
        $events->listen(WritingKey::class, static fn (): int|false => file_put_contents($store->path('test-page'), 'data'));
        $repository->setEventDispatcher($events);

        $this->expectException(ErrorException::class);
        $this->writeWithWarningsAsExceptions($repository, $omitPath);
    }

    private function writeWithWarningsAsExceptions(Repository $repository, bool $omitPath): void
    {
        $level = error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message) use ($omitPath): bool {
            if ((error_reporting() & $severity) !== 0) {
                if ($omitPath && str_starts_with($message, 'file_put_contents(')) {
                    $message = 'file_put_contents(): Failed to open stream: No such file or directory';
                }

                throw new ErrorException($message, 0, $severity);
            }

            return false;
        });
        try {
            (new LaravelPageCache($repository))->put('test-page', ['html' => 'Unwritten']);
        } finally {
            restore_error_handler();
            error_reporting($level);
        }
    }

    public function test_each_put_writes_only_the_value_no_shared_index(): void
    {
        $writes = 0;
        $store = new class($writes) extends ArrayStore
        {
            public function __construct(private int &$writes)
            {
                parent::__construct();
            }

            /** @param mixed $value */
            public function put($key, $value, $seconds): bool
            {
                $this->writes++;

                return parent::put($key, $value, $seconds);
            }
        };
        $repo = new Repository($store);
        $cache = new LaravelPageCache($repo, ttlSeconds: 600);
        $scope = $this->scope('site-a', str_repeat('a', 64));
        $key = PageRequest::buildKey($scope, releaseNo: 1, path: '/home', locale: 'ru');

        $cache->put($key, ['html' => '<h1>1</h1>']);
        $cache->put($key, ['html' => '<h1>2</h1>']);
        self::assertSame(2, $writes);
        self::assertNull($repo->get('pub:page-cache:index'));
        self::assertSame(['html' => '<h1>2</h1>'], $cache->get($key));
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
