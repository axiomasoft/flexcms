<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Flex\Content\Preview\PreviewTicketStore;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextTenantResolver;
use Flex\Foundation\Context\Internal\LocalWorkTransactions;
use Flex\Foundation\Context\Laravel\OctaneLifecycleSubscriber;
use Flex\Foundation\Context\Laravel\WorkQueueBoundary;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Context\UnboundContext;
use Flex\Foundation\Modules\Middleware\EnsureModuleActive;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\Adapters\ExtensionDisplay;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Cache\PersistentReleaseStore;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Runtime\TenantSqlGuard;
use Flex\Site\Capabilities\SiteCapabilities;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssembledAppTestCase;

final class AssembledOctaneStateTest extends AssembledAppTestCase
{
    public function test_package_providers_register_all_resettable_singletons_into_worker_state_registry_and_config_lists_only_registry(): void
    {
        self::assertSame([WorkerStateRegistry::class], config('octane.flush'));

        $expectedSingletons = [
            ContextStateHolder::class,
            ExecutionContextTenantResolver::class,
            LocalWorkTransactions::class,
            WorkQueueBoundary::class,
            EnsureModuleActive::class,
            PanelContributionRegistry::class,
            StateMachineSqlGuard::class,
            TenantSqlGuard::class,
            PersistentReleaseStore::class,
            ReleaseStore::class,
            CandidateStore::class,
            PageCache::class,
            ExtensionDisplay::class,
            PreviewTicketStore::class,
        ];

        $resolvedClasses = [];
        foreach ($expectedSingletons as $abstract) {
            $instance = $this->app->make($abstract);
            $resolvedClasses[] = $instance::class;
        }

        self::assertContains(LaravelPageCache::class, $resolvedClasses);

        $registered = $this->app->make(WorkerStateRegistry::class)->registeredNames();
        foreach ($resolvedClasses as $class) {
            self::assertContains($class, $registered, "Expected {$class} to be registered in WorkerStateRegistry by its package provider.");
        }
    }

    public function test_octane_lifecycle_boundary_resets_registered_singletons_and_drops_scoped_site_capabilities(): void
    {
        $holder = $this->app->make(ContextStateHolder::class);
        $panelRegistry = $this->app->make(PanelContributionRegistry::class);
        $ticketStore = $this->app->make(PreviewTicketStore::class);
        $extensionDisplay = $this->app->make(ExtensionDisplay::class);
        $siteCaps = $this->app->make(SiteCapabilities::class);

        $ctx = new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->installationId, 'site', $this->siteId),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        );

        $holder->bind($ctx);
        $panelRegistry->setActiveSitesCount(5);
        $panelRegistry->overrideFeatures([]);
        $extensionDisplay->setGrant($ctx, 'pkg/demo', true, 1);
        $siteCaps->enable('request-only-cap');

        self::assertSame(5, $panelRegistry->getActiveSitesCount());
        self::assertFalse($panelRegistry->hasFeature('chat'));
        self::assertTrue($extensionDisplay->forRender($ctx, 'pkg/demo', 1)['allowed']);
        self::assertTrue($siteCaps->has('request-only-cap'));

        // Resolve remaining singletons so all 14 are registered before firing the lifecycle boundary.
        foreach ([
            ExecutionContextTenantResolver::class,
            LocalWorkTransactions::class,
            WorkQueueBoundary::class,
            EnsureModuleActive::class,
            StateMachineSqlGuard::class,
            TenantSqlGuard::class,
            PersistentReleaseStore::class,
            ReleaseStore::class,
            CandidateStore::class,
            PageCache::class,
        ] as $abstract) {
            $this->app->make($abstract);
        }

        $report = $this->app->make(OctaneLifecycleSubscriber::class)->handleLifecycleEvent(
            (object) ['app' => $this->app, 'sandbox' => $this->app],
        );

        self::assertTrue($report->isClean(), implode('; ', $report->errors));
        self::assertGreaterThanOrEqual(14, $report->resetCount);
        self::assertInstanceOf(UnboundContext::class, $holder->current());
        self::assertSame(1, $panelRegistry->getActiveSitesCount());
        self::assertTrue($panelRegistry->hasFeature('chat'));
        self::assertFalse($extensionDisplay->forRender($ctx, 'pkg/demo', 1)['allowed']);
        self::assertSame('grant_missing', $extensionDisplay->forRender($ctx, 'pkg/demo', 1)['reason']);
        self::assertSame(0, $ticketStore->memoryCount());

        $freshCaps = $this->app->make(SiteCapabilities::class);
        self::assertNotSame($siteCaps, $freshCaps);
        self::assertFalse($freshCaps->has('request-only-cap'));
        self::assertTrue($freshCaps->has('chat'));
    }
}
