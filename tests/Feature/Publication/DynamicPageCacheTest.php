<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use DateTimeImmutable;
use Flex\Access\GuestPrincipal;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\Placement;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Publication\BlockSnapshotRegistry;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Contracts\BlockSnapshotProvider;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Data\WarmResult;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Events\WarmPublishedPage;
use Flex\Publication\Exceptions\PageCacheWriteFailed;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Queries\ResolvePage;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use PHPUnit\Framework\Assert;

final class DynamicPageCacheTest extends PublicationTestCase
{
    private ResolvePage $pages;

    private LaravelPageCache $cache;

    private BlockSnapshotRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cache = new LaravelPageCache(new CacheRepository(new ArrayStore(true)));
        $this->registry = new BlockSnapshotRegistry;
        $this->pages = new ResolvePage(
            new ReleaseRows($this->conn()),
            $this->makeAuthorizer(),
            $this->makeDocumentRepository(),
            $this->compiledBlockRegistry(),
            $this->cache,
            snapshotRegistry: $this->registry,
        );
    }

    public function test_guest_sees_recovery_and_fresh_live_values_on_the_same_release(): void
    {
        $this->registry->register($this->provider(live: true));
        [$key] = $this->publishPage();

        $this->assertUncachedRead($key, 'fallback');
        $this->assertUncachedRead($key, 'live-2');
        $this->assertUncachedRead($key, 'live-3');
    }

    public function test_web_provider_registration_invalidates_a_projection_from_a_static_worker(): void
    {
        [$key, $event] = $this->publishPage();
        self::assertSame([$key], $this->warm($event)->cacheKeys);
        $this->registry->register($this->provider(live: true));

        self::assertFalse($this->read()->cacheHit);
        self::assertSame('live-2', $this->read()->blocks[0]['data']['markdown']);
    }

    public function test_warming_skips_required_live_blocks_before_calling_unavailable_services(): void
    {
        $this->registry->register($this->provider(live: true));
        [, $event] = $this->publishPage(required: true);
        self::assertSame([], $this->warm($event)->cacheKeys);
    }

    public function test_warming_never_stores_the_temporary_fallback_or_recovered_data(): void
    {
        $this->registry->register($this->provider(live: true));
        [$key, $event] = $this->publishPage();

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $result = $this->warm($event);
            self::assertSame('warmed', $result->status);
            self::assertSame([], $result->cacheKeys);
            self::assertFalse($this->cache->has($key));
        }
        // The worker never calls the live service. The first call still sees the outage.
        $this->assertUncachedRead($key, 'fallback');
        $this->assertUncachedRead($key, 'live-2');
    }

    public function test_the_same_rich_text_without_a_live_provider_warms_and_hits(): void
    {
        [$key, $event] = $this->publishPage();

        self::assertSame([$key], $this->warm($event)->cacheKeys);
        self::assertTrue($this->cache->has($key));
        self::assertTrue($this->read()->cacheHit);
    }

    public function test_blocked_page_store_allows_a_read_but_keeps_warm_delivery_retryable(): void
    {
        [, $event] = $this->publishPage();
        $this->pages = new ResolvePage(
            new ReleaseRows($this->conn()),
            $this->makeAuthorizer(),
            $this->makeDocumentRepository(),
            $this->compiledBlockRegistry(),
            new LaravelPageCache(new CacheRepository(new FileStore(new Filesystem, __FILE__))),
            snapshotRegistry: $this->registry,
        );

        $level = error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            (new HandleExceptions)->handleError($level, $message, $file, $line);

            return false;
        }, E_WARNING);
        try {
            $view = $this->read();
            self::assertSame(200, $view->status);
            self::assertFalse($view->cacheHit);
            self::assertNull($view->cacheKey);
            $this->expectException(PageCacheWriteFailed::class);
            $this->warm($event);
        } finally {
            restore_error_handler();
            error_reporting($level);
        }
    }

    public function test_anonymous_read_passes_guest_to_the_required_collection_loader(): void
    {
        $this->app?->instance('translator', new Translator(new ArrayLoader, 'ru'));
        $this->registry->register($this->provider(live: false));
        $this->publishPage(required: true);

        $view = $this->read();
        self::assertSame(200, $view->status);
        self::assertSame('ok', $view->blocks[0]['status']);
        self::assertSame('Delivery', $view->entities['news:1']['title']);
    }

    private function assertUncachedRead(string $key, string $expected): void
    {
        $view = $this->read();
        self::assertSame(200, $view->status);
        self::assertSame($expected, $view->blocks[0]['data']['markdown']);
        self::assertFalse($view->cacheHit);
        self::assertNull($view->cacheKey);
        self::assertFalse($this->cache->has($key));
    }

    private function read(): PageView
    {
        return $this->pages->handle($this->makeContext(), null, new PageRequest('/delivery', 'shop.test', 'html'));
    }

    private function warm(PublicationReleased $event): WarmResult
    {
        $scope = $this->makeContext();
        $binding = new DataScope('default', self::TENANT_ID, self::SITE_ID, 'default', 1, 'default', $scope->restoreEpoch, 'user', self::AUTHOR_ID);
        $worker = new WarmPublishedPage(new ReleaseRows($this->conn()), $this->pages, $this->makeAuthorizer());

        return $worker->handle($scope, null, $event->envelope($binding, 'm-1', 'c-1', new DateTimeImmutable), $binding);
    }

    /** @return array{string, PublicationReleased} */
    private function publishPage(bool $required = false): array
    {
        $ctx = $this->makeContext();
        $doc = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'seo' => ['title' => 'Delivery', 'index' => true],
            'slots' => ['main' => [[
                'instance' => 'intro',
                'type' => 'core.rich-text',
                'schemaVersion' => 1,
                'overrides' => ['markdown' => 'fallback'],
                'origin' => ['required' => $required],
            ]]],
        ];
        $sealed = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Delivery', $doc, 'seal');
        $receipt = $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $sealed['revision'], 'document' => $doc, 'slug' => 'delivery']],
        ], 'publish');
        $event = new PublicationReleased(self::INSTALL_ID, self::SITE_ID, null, $receipt->releaseNo, $receipt->manifestHash);
        $key = PageRequest::buildKey($ctx, $receipt->releaseNo, '/delivery', $ctx->locale, 'html', $receipt->manifestHash);

        return [$key, $event];
    }

    private function provider(bool $live): BlockSnapshotProvider
    {
        return new class($live) implements BlockSnapshotProvider
        {
            private int $calls = 0;

            public function __construct(private readonly bool $live) {}

            public function supportsBlock(string $blockType): bool
            {
                return $blockType === 'core.rich-text';
            }

            public function isLive(string $blockType): bool
            {
                return $this->live;
            }

            public function resolveLive(ExecutionContext $scope, Principal $viewer, Placement $placement, array $context): ?array
            {
                if (++$this->calls === 1) {
                    return null;
                }
                $data = ['markdown' => 'live-'.$this->calls];

                return [
                    'block' => ['instance' => $placement->instance, 'type' => $placement->type, 'status' => 'ok', 'data' => $data],
                    'viewData' => (object) $data,
                    'entities' => [],
                    'requestCache' => [],
                ];
            }

            public function supportsSource(string $source): bool
            {
                return $source === 'news';
            }

            public function planReference(ExecutionContext $scope, Principal $viewer, Placement $placement, array $context): array
            {
                Assert::assertTrue($context['required']);

                return [
                    'referenceInput' => [
                        'instance' => $placement->instance,
                        'source' => 'news',
                        'entityPrefix' => 'news',
                        'required' => $context['required'],
                        'limit' => $context['limit'],
                        'allowedFields' => ['id', 'title'],
                    ],
                    'entryMeta' => ['collection' => 'news'],
                ];
            }

            public function loadGroupItems(ExecutionContext $scope, Principal $viewer, Manifest $manifest, array $group): array
            {
                Assert::assertSame(GuestPrincipal::instance(), $viewer);

                return [['id' => '1', 'title' => 'Delivery']];
            }

            public function requiredCollections(Placement $placement): array
            {
                return $this->live ? [] : ['news'];
            }

            public function prepareSnapshot(ExecutionContext $scope, Principal $viewer, string $collection, ?Manifest $base): ?array
            {
                return null;
            }

            public function schemaDefaults(string $blockType): array
            {
                return [];
            }
        };
    }
}
