<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Content\Preview\PreviewTicketStore;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\Internal\LocalWorkTransactions;
use Flex\Foundation\Context\Laravel\OctaneLifecycleSubscriber;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Context\UnboundContext;
use Flex\Foundation\Modules\Contracts\ModuleStateStore;
use Flex\Foundation\Modules\Middleware\EnsureModuleActive;
use Flex\Kernel\Runtime\WorkerRuntimeKind;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\Adapters\ExtensionDisplay;
use Flex\Publication\Cache\PersistentReleaseStore;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use Flex\Runtime\Worker\WorkerLifecycleManager;
use Flex\Site\Capabilities\SiteCapabilities;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Enums\IsolationMode;

final class OctaneWorkerIsolationTest extends TestCase
{
    public function test_octane_lifecycle_subscriber_resets_sandbox_and_base_app_across_all_events(): void
    {
        $baseApp = new Container;
        $baseRegistry = new WorkerStateRegistry;
        $baseHolder = new ContextStateHolder;
        $baseRunner = new ExecutionContextRunner($baseHolder);
        $baseRegistry->register($baseHolder);
        $baseApp->instance(ContextStateHolder::class, $baseHolder);
        $baseApp->instance(ExecutionContextRunner::class, $baseRunner);
        $baseApp->instance(WorkerStateRegistry::class, $baseRegistry);

        $sandbox = new Container;
        $sandboxRegistry = new WorkerStateRegistry;
        $sandboxHolder = new ContextStateHolder;
        $sandboxRunner = new ExecutionContextRunner($sandboxHolder);
        $sandboxCaps = new SiteCapabilities;
        $sandboxRegistry->register($sandboxHolder)->register($sandboxCaps);
        $sandbox->instance(ContextStateHolder::class, $sandboxHolder);
        $sandbox->instance(ExecutionContextRunner::class, $sandboxRunner);
        $sandbox->instance(WorkerStateRegistry::class, $sandboxRegistry);

        $subscriber = new OctaneLifecycleSubscriber;
        $dispatcher = new Dispatcher($baseApp);
        $subscriber->subscribe($dispatcher);

        $ctx = $this->makeContext('tenant-a', 'site-a');

        foreach (OctaneLifecycleSubscriber::OCTANE_EVENTS as $eventName) {
            $baseHolder->bind($ctx);
            $sandboxHolder->bind($ctx);
            $sandboxCaps->enable('feature-'.$eventName);

            $event = (object) ['app' => $baseApp, 'sandbox' => $sandbox];
            $report = $subscriber->handleLifecycleEvent($event);

            self::assertTrue($report->isClean());
            self::assertSame(WorkerRuntimeKind::Octane, $report->runtime);
            self::assertInstanceOf(UnboundContext::class, $baseHolder->current());
            self::assertInstanceOf(UnboundContext::class, $sandboxHolder->current());
            self::assertSame([], $sandboxCaps->all());
        }
    }

    public function test_250_consecutive_worker_cycles_isolate_all_tenants_and_survive_exceptions(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);

        $tmpDir = sys_get_temp_dir().'/flexcms-octane-rel-'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);

        try {
            $registry = new WorkerStateRegistry;
            $holder = new ContextStateHolder;
            $runner = new ExecutionContextRunner($holder);
            $localTx = new LocalWorkTransactions;
            $siteCaps = new SiteCapabilities;
            $panelRegistry = new PanelContributionRegistry;
            $panelRegistry->installFeature('chat');
            $panelRegistry->register(new PanelContribution(moduleId: 'boot/demo'));

            $cache = new CacheRepository(new ArrayStore);
            $persistentRelease = new PersistentReleaseStore(cache: $cache, storageDir: $tmpDir, maxMemoryRegistries: 4, maxMemoryInvalidations: 4);
            $releaseStore = new ReleaseStore(persistent: $persistentRelease, maxRetained: 4, maxInvalidated: 4);
            $candidateStore = new CandidateStore(cache: $cache);
            $extensionDisplay = new ExtensionDisplay;
            $ticketStore = new PreviewTicketStore(maxMemoryTickets: 8);

            $moduleStatuses = ['tenant-a' => ['blog' => 'enabled'], 'tenant-b' => ['blog' => 'disabled']];
            $stateStore = new class($holder, $moduleStatuses) implements ModuleStateStore
            {
                /** @param array<string, array<string, string>> $statuses */
                public function __construct(
                    private readonly ContextStateHolder $holder,
                    private readonly array $statuses,
                ) {}

                public function currentEpoch(): int
                {
                    return 1; // Intentionally identical epoch across tenants!
                }

                public function activeModules(): array
                {
                    $ctx = $this->holder->current();

                    return $ctx instanceof ExecutionContext ? ($this->statuses[$ctx->tenantId] ?? []) : [];
                }

                public function statusOf(string $module): string
                {
                    return $this->activeModules()[$module] ?? 'disabled';
                }

                public function isModuleActive(string $module): bool
                {
                    return $this->statusOf($module) === 'enabled';
                }

                public function setModuleState(string $module, string $status): int
                {
                    return 1;
                }
            };
            $middleware = new EnsureModuleActive($stateStore);

            $registry
                ->register($holder)
                ->register($localTx)
                ->register($siteCaps)
                ->register($panelRegistry)
                ->register($middleware)
                ->register($persistentRelease)
                ->register($releaseStore)
                ->register($candidateStore)
                ->register($extensionDisplay)
                ->register($ticketStore);

            $container->instance(ContextStateHolder::class, $holder);
            $container->instance(ExecutionContextRunner::class, $runner);
            $container->instance(WorkerStateRegistry::class, $registry);

            $manager = new WorkerLifecycleManager($registry);
            $caught = 0;

            for ($i = 1; $i <= 250; $i++) {
                $isTenantA = ($i % 2) === 1;
                $tenantId = $isTenantA ? 'tenant-a' : 'tenant-b';
                $siteId = $isTenantA ? 'site-a' : 'site-b';
                $ctx = $this->makeContext($tenantId, $siteId);

                try {
                    $manager->runCycle(function () use (
                        $i,
                        $isTenantA,
                        $ctx,
                        $holder,
                        $siteCaps,
                        $panelRegistry,
                        $middleware,
                        $persistentRelease,
                        $releaseStore,
                        $extensionDisplay,
                        $ticketStore,
                        $tmpDir,
                    ): void {
                        // Every cycle starts completely clean.
                        self::assertInstanceOf(UnboundContext::class, $holder->current());
                        self::assertSame([], $siteCaps->all());
                        self::assertSame(1, $panelRegistry->getActiveSitesCount());
                        self::assertSame(['chat'], $panelRegistry->installedFeatures());
                        self::assertSame(['chat'], $panelRegistry->enabledFeatures());
                        self::assertTrue($panelRegistry->hasFeature('chat'));
                        self::assertFalse($panelRegistry->hasFeature('forms'));
                        self::assertSame(0, $persistentRelease->memoryCount());
                        self::assertSame(0, $ticketStore->memoryCount());
                        // Boot-time panel contribution is ALWAYS preserved across resets.
                        self::assertCount(1, $panelRegistry->allContributions());

                        $holder->bind($ctx);
                        $siteCaps->enable("cap-{$ctx->tenantId}-{$i}");
                        $panelRegistry->setActiveSitesCount($isTenantA ? 3 : 7);
                        $panelRegistry->overrideFeatures($isTenantA ? ['forms'] : ['chat']);

                        $response = $middleware->handle(
                            Request::create('/blog'),
                            static fn (): Response => new Response('ok', 200),
                            'blog',
                        );
                        self::assertSame($isTenantA ? 200 : 404, $response->getStatusCode());

                        $extensionDisplay->setGrant($ctx, 'pkg/demo', $isTenantA, 1);
                        self::assertSame($isTenantA, $extensionDisplay->forRender($ctx, 'pkg/demo', 1)['allowed']);

                        $ticketStore->put("tok-{$i}", ['consumed' => false]);
                        $persistentRelease->register($this->makeRegistry("rel-{$i}", $tmpDir));
                        $releaseStore->invalidate("rel-{$i}");

                        if ($i % 5 === 0) {
                            throw new RuntimeException("Simulated worker failure #{$i}");
                        }
                    }, $container);
                } catch (RuntimeException) {
                    $caught++;
                }
            }

            self::assertSame(50, $caught);
            self::assertInstanceOf(UnboundContext::class, $holder->current());
            self::assertSame([], $siteCaps->all());
            self::assertSame(0, $persistentRelease->memoryCount());
            self::assertSame(0, $persistentRelease->invalidationMemoryCount());
            self::assertSame(0, $ticketStore->memoryCount());
            self::assertCount(1, $panelRegistry->allContributions());
            self::assertTrue($panelRegistry->hasFeature('chat'));
            self::assertFalse($panelRegistry->hasFeature('forms'));
            self::assertSame(['chat'], $panelRegistry->enabledFeatures());
            // Durable backing store survives worker RAM flush.
            self::assertInstanceOf(BlockRegistry::class, $persistentRelease->find('rel-250'));
        } finally {
            Container::setInstance($previous);
            $this->removeTree($tmpDir);
        }
    }

    public function test_boot_installed_features_persist_across_three_reset_cycles_while_overrides_clear(): void
    {
        $registry = new PanelContributionRegistry;
        $registry->installFeature('chat')->installFeature('forms');

        for ($cycle = 1; $cycle <= 3; $cycle++) {
            self::assertSame(['chat', 'forms'], $registry->installedFeatures());
            self::assertSame(['chat', 'forms'], $registry->enabledFeatures());
            self::assertTrue($registry->hasFeature('chat'));
            self::assertTrue($registry->hasFeature('forms'));

            $registry->overrideFeatures($cycle === 2 ? ['custom'] : []);
            self::assertSame($cycle === 2, $registry->hasFeature('custom'));
            self::assertFalse($registry->hasFeature('chat'));

            $registry->reset();
            self::assertTrue($registry->hasFeature('chat'));
            self::assertTrue($registry->hasFeature('forms'));
            self::assertFalse($registry->hasFeature('custom'));
        }
    }

    public function test_bounded_in_process_caches_never_grow_unbounded_within_a_single_cycle(): void
    {
        $ticketStore = new PreviewTicketStore(maxMemoryTickets: 10);
        for ($i = 1; $i <= 300; $i++) {
            $ticketStore->put("ticket-{$i}", ['idx' => $i]);
        }
        self::assertSame(10, $ticketStore->memoryCount());
        self::assertNull($ticketStore->get('ticket-1'));
        self::assertSame(['idx' => 300], $ticketStore->get('ticket-300'));

        $tmpDir = sys_get_temp_dir().'/flexcms-bounded-rel-'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        try {
            $store = new PersistentReleaseStore(
                cache: new CacheRepository(new ArrayStore),
                storageDir: $tmpDir,
                maxMemoryRegistries: 5,
                maxMemoryInvalidations: 7,
            );
            for ($i = 1; $i <= 40; $i++) {
                $store->register($this->makeRegistry("r-{$i}", $tmpDir));
                $store->invalidate("r-{$i}");
            }
            self::assertSame(5, $store->memoryCount());
            self::assertSame(7, $store->invalidationMemoryCount());
            $store->reset();
            self::assertSame(0, $store->memoryCount());
            self::assertSame(0, $store->invalidationMemoryCount());
            // Durable disk/cache entry is still retrievable after reset().
            self::assertNotNull($store->find('r-1'));
        } finally {
            $this->removeTree($tmpDir);
        }
    }

    private function makeContext(string $tenantId, string $siteId): ExecutionContext
    {
        return new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', $siteId),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    private function makeRegistry(string $releaseId, string $baseDir): BlockRegistry
    {
        $assetsDir = $baseDir.'/public/'.$releaseId;
        if (! is_dir($assetsDir)) {
            mkdir($assetsDir, 0700, true);
        }
        $manifest = [
            'release' => $releaseId,
            'baseRelease' => 'b1',
            'profile' => 'cms',
            'assets' => [],
            'javascript' => [],
        ];
        file_put_contents($assetsDir.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $assets = new ReleaseAssets(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: 'cms',
            themeply: [],
            themeAssets: [],
            entries: [],
            manifestRelativePath: $releaseId.'/manifest.json',
            publicAssetsDir: $baseDir.'/public',
            manifest: $manifest,
        );
        $placeholder = new BlockRegistry(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: 'cms',
            blocks: [],
            themes: [],
            projects: [],
            assets: $assets,
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: $baseDir.'/views',
            checksum: '',
        );
        $payload = $placeholder->toCacheArray();
        unset($payload['checksum']);
        $checksum = BlockRegistry::computeChecksum($payload);

        return new BlockRegistry(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: 'cms',
            blocks: [],
            themes: [],
            projects: [],
            assets: $assets,
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: $baseDir.'/views',
            checksum: $checksum,
        );
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isLink() || ! $item->isDir() ? @unlink($item->getPathname()) : @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
