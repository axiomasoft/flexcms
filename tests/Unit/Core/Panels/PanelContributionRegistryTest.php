<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Panels;

use Closure;
use Filament\Panel;
use Flex\Extensions\Filament\ExtensionResource;
use Flex\Forms\Filament\FormResource;
use Flex\Forms\Filament\FormsPanelContribution;
use Flex\Forms\Filament\SubmissionResource;
use Flex\Forms\FormsModule;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Media\Filament\MediaLibraryPage;
use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\NavGroupContribution;
use Flex\Panels\Data\NavItemContribution;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Data\SettingsContribution;
use Flex\Panels\Data\SlotContribution;
use Flex\Panels\Laravel\PanelContributions;
use Flex\Panels\Pages\FlexDashboard;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Security\FeatureGatedFilamentSurfaceGate;
use Flex\Site\SiteModule;
use Flex\System\Filament\DoctorPage;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\PackmanFilamentPlugin;
use PHPUnit\Framework\TestCase;
use UnitEnum;

final class PanelContributionRegistryTest extends TestCase
{
    private ?Container $previousContainer = null;

    private ?Application $app = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->app = new Application(dirname(__DIR__, 4));
        Container::setInstance($this->app);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        $this->app = null;
        parent::tearDown();
    }

    public function test_isolated_providers_register_before_and_after_first_resolution(): void
    {
        $app = $this->app;
        self::assertNotNull($app);
        $app->singleton(PanelContributionRegistry::class);
        PanelContributions::register($app, FormsModule::class, feature: 'forms');
        self::assertFalse($app->resolved(PanelContributionRegistry::class));

        $registry = $app->make(PanelContributionRegistry::class);
        self::assertTrue($registry->hasFeature('forms'));
        self::assertCount(1, $registry->contributionsForModule('flexcms/forms'));

        PanelContributions::register($app, SiteModule::class);
        self::assertCount(1, $registry->contributionsForModule('flexcms/site'));
    }

    public function test_compiled_contributors_are_not_created_again_by_providers(): void
    {
        $app = $this->app;
        self::assertNotNull($app);
        $compiled = new CompiledModules(
            schemaVersion: CompiledModules::SCHEMA_VERSION,
            stateEpoch: 1,
            containsClosures: false,
            discoveryOrder: DiscoverySource::orderedValues(),
            modules: [new ModuleDescriptor(
                name: 'vendor/multi',
                class: CompiledOnlyPanelModule::class,
                source: DiscoverySource::Official,
                panelContributions: [FirstMultiProvider::class],
            )],
        );
        $registry = (new PanelContributionRegistry)->loadFromCompiledModules($compiled);
        $app->instance(PanelContributionRegistry::class, $registry);
        PanelContributions::register($app, CompiledOnlyPanelModule::class, feature: 'multi');

        self::assertCount(1, $registry->contributionsForModule('vendor/multi'));
        self::assertTrue($registry->hasFeature('multi'));
    }

    public function test_merges_multiple_panel_providers_for_same_module(): void
    {
        $compiled = new CompiledModules(
            schemaVersion: CompiledModules::SCHEMA_VERSION,
            stateEpoch: 1,
            containsClosures: false,
            discoveryOrder: DiscoverySource::orderedValues(),
            modules: [
                new ModuleDescriptor(
                    name: 'vendor/multi',
                    class: 'Vendor\\Multi\\MultiModule',
                    source: DiscoverySource::Official,
                    panelContributions: [FirstMultiProvider::class, SecondMultiProvider::class],
                ),
            ],
        );

        $registry = (new PanelContributionRegistry)->loadFromCompiledModules($compiled);

        self::assertTrue($registry->has('vendor/multi'));
        self::assertCount(2, $registry->contributionsForModule('vendor/multi'));

        $panel = Panel::make()->id('admin')->path('admin');
        $registry->applyToPanel($panel);

        self::assertContains(ExtensionResource::class, $panel->getResources());
        self::assertContains(DoctorPage::class, $panel->getPages());
        self::assertContains(MediaLibraryPage::class, $panel->getPages());

        self::assertCount(2, $registry->slotsFor('content.document.form.tabs'));
        self::assertCount(2, $registry->allSettings());
        self::assertCount(2, $registry->navigation()->items('content'));
    }

    public function test_rejects_non_contributor_classes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PanelContributionRegistry)->registerContributors('vendor/multi', [Panel::class]);
    }

    public function test_rejects_contributors_claiming_another_module(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PanelContributionRegistry)->registerContributors('vendor/other', [FirstMultiProvider::class]);
    }

    public function test_isolates_contributions_by_panel_id_and_applies_idempotently(): void
    {
        $registry = (new PanelContributionRegistry)
            ->register(new PanelContribution(
                moduleId: 'flexcms/admin-only',
                resources: [ExtensionResource::class],
                pages: [MediaLibraryPage::class],
                panels: ['admin'],
            ))
            ->register(new PanelContribution(
                moduleId: 'flexcms/internal-only',
                resources: [FormResource::class],
                pages: [DoctorPage::class],
                panels: ['internal'],
            ))
            ->register(new PanelContribution(
                moduleId: 'flexcms/shared',
                pages: [FlexDashboard::class],
                panels: ['admin', 'internal'],
            ));

        $adminPanel = Panel::make()->id('admin')->path('admin');
        $internalPanel = Panel::make()->id('internal')->path('internal');

        $registry->applyToPanel($adminPanel);
        $registry->applyToPanel($adminPanel); // idempotent second call
        $registry->applyToPanel($internalPanel);

        self::assertSame([ExtensionResource::class], $adminPanel->getResources());
        self::assertContains(MediaLibraryPage::class, $adminPanel->getPages());
        self::assertContains(FlexDashboard::class, $adminPanel->getPages());
        self::assertNotContains(FormResource::class, $adminPanel->getResources());
        self::assertNotContains(DoctorPage::class, $adminPanel->getPages());

        self::assertSame([FormResource::class], $internalPanel->getResources());
        self::assertContains(DoctorPage::class, $internalPanel->getPages());
        self::assertContains(FlexDashboard::class, $internalPanel->getPages());
        self::assertNotContains(ExtensionResource::class, $internalPanel->getResources());
        self::assertNotContains(MediaLibraryPage::class, $internalPanel->getPages());
    }

    public function test_isolates_nav_groups_and_nav_items_by_panel_id(): void
    {
        $nav = NavigationRegistry::withCoreGroups();
        $nav->registerGroup(new NavGroupContribution(
            id: 'global-ops',
            labelKey: 'global::nav.ops',
            fallbackLabel: 'Global Ops',
            after: NavigationRegistry::GROUP_CONTENT,
        ));

        (new PanelContributionRegistry(navigation: $nav))
            ->register(new PanelContribution(
                moduleId: 'flexcms/admin-nav',
                panels: ['admin'],
                navGroups: [new NavGroupContribution(
                    id: 'admin-ops',
                    labelKey: 'admin::nav.ops',
                    fallbackLabel: 'Admin Ops',
                    after: NavigationRegistry::GROUP_CONTENT,
                )],
                navItems: [new NavItemContribution(
                    id: 'admin.item',
                    groupId: 'admin-ops',
                    labelKey: 'admin::item',
                    target: NavTarget::url('/admin-item'),
                )],
            ))
            ->register(new PanelContribution(
                moduleId: 'flexcms/internal-nav',
                panels: ['internal'],
                navGroups: [new NavGroupContribution(
                    id: 'internal-ops',
                    labelKey: 'internal::nav.ops',
                    fallbackLabel: 'Internal Ops',
                    after: NavigationRegistry::GROUP_CONTENT,
                )],
                navItems: [new NavItemContribution(
                    id: 'internal.item',
                    groupId: 'internal-ops',
                    labelKey: 'internal::item',
                    target: NavTarget::url('/internal-item'),
                )],
            ))
            ->register(new PanelContribution(
                moduleId: 'flexcms/shared-nav',
                panels: ['admin', 'internal'],
                navGroups: [new NavGroupContribution(
                    id: 'shared-ops',
                    labelKey: 'shared::nav.ops',
                    fallbackLabel: 'Shared Ops',
                    after: NavigationRegistry::GROUP_CONTENT,
                )],
                navItems: [new NavItemContribution(
                    id: 'shared.item',
                    groupId: 'shared-ops',
                    labelKey: 'shared::item',
                    target: NavTarget::url('/shared-item'),
                )],
            ));

        $adminGroupIds = array_column($nav->groups('admin'), 'id');
        $adminItemIds = array_column($nav->items(panelId: 'admin'), 'id');
        $adminFilamentGroups = array_keys($nav->filamentNavigationGroups('admin'));

        self::assertContains('global-ops', $adminGroupIds);
        self::assertContains('admin-ops', $adminGroupIds);
        self::assertContains('shared-ops', $adminGroupIds);
        self::assertNotContains('internal-ops', $adminGroupIds);
        self::assertContains('admin.item', $adminItemIds);
        self::assertContains('shared.item', $adminItemIds);
        self::assertNotContains('internal.item', $adminItemIds);
        self::assertTrue($nav->hasGroup('global-ops', 'admin'));
        self::assertTrue($nav->hasGroup('admin-ops', 'admin'));
        self::assertTrue($nav->hasGroup('shared-ops', 'admin'));
        self::assertFalse($nav->hasGroup('internal-ops', 'admin'));
        self::assertContains('global-ops', $adminFilamentGroups);
        self::assertContains('admin-ops', $adminFilamentGroups);
        self::assertContains('shared-ops', $adminFilamentGroups);
        self::assertNotContains('internal-ops', $adminFilamentGroups);

        $internalGroupIds = array_column($nav->groups('internal'), 'id');
        $internalItemIds = array_column($nav->items(panelId: 'internal'), 'id');
        $internalFilamentGroups = array_keys($nav->filamentNavigationGroups('internal'));

        self::assertContains('global-ops', $internalGroupIds);
        self::assertContains('internal-ops', $internalGroupIds);
        self::assertContains('shared-ops', $internalGroupIds);
        self::assertNotContains('admin-ops', $internalGroupIds);
        self::assertContains('internal.item', $internalItemIds);
        self::assertContains('shared.item', $internalItemIds);
        self::assertNotContains('admin.item', $internalItemIds);
        self::assertTrue($nav->hasGroup('global-ops', 'internal'));
        self::assertTrue($nav->hasGroup('internal-ops', 'internal'));
        self::assertTrue($nav->hasGroup('shared-ops', 'internal'));
        self::assertFalse($nav->hasGroup('admin-ops', 'internal'));
        self::assertContains('global-ops', $internalFilamentGroups);
        self::assertContains('internal-ops', $internalFilamentGroups);
        self::assertContains('shared-ops', $internalFilamentGroups);
        self::assertNotContains('admin-ops', $internalFilamentGroups);
    }

    public function test_feature_toggle_works_at_runtime_after_unconditional_panel_registration(): void
    {
        $container = $this->app;
        self::assertInstanceOf(Application::class, $container);

        $registry = (new PanelContributionRegistry)
            ->register(FormsPanelContribution::contribution());
        $container->instance(PanelContributionRegistry::class, $registry);

        // Unconditional route registration even when feature 'forms' is disabled (route:cache safe).
        $panel = Panel::make()->id('admin')->path('admin');
        $registry->applyToPanel($panel);
        self::assertContains(FormResource::class, $panel->getResources());
        self::assertContains(SubmissionResource::class, $panel->getResources());

        $innerGate = new AllowAllSurfaceGate;
        $gated = new FeatureGatedFilamentSurfaceGate($innerGate, $registry);
        $plugin = self::makePackmanPlugin('admin');

        // Feature OFF: nav hidden and access denied 403.
        self::assertFalse($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));
        self::assertFalse(FormResource::shouldRegisterNavigation());
        $denied = $gated->authorizeResource(FormResource::class, 'viewAny', null, $plugin);
        self::assertTrue($denied->denied());
        self::assertSame(403, $denied->status());
        self::assertSame('feature_disabled', $denied->message());
        self::assertSame(0, $innerGate->calls);

        // Feature ON at runtime: nav visible and delegated to inner gate.
        $registry->installFeature('forms');
        self::assertTrue($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));
        self::assertTrue(FormResource::shouldRegisterNavigation());
        $allowed = $gated->authorizeResource(FormResource::class, 'viewAny', null, $plugin);
        self::assertTrue($allowed->allowed());
        self::assertSame(1, $innerGate->calls);

        // Override OFF for a request: immediately denied, while installed feature persists after reset.
        $registry->overrideFeatures([]);
        self::assertFalse(FormResource::shouldRegisterNavigation());
        self::assertTrue($gated->authorizeResource(FormResource::class, 'viewAny', null, $plugin)->denied());

        $registry->reset();
        self::assertTrue($registry->hasFeature('forms'));
        self::assertTrue(FormResource::shouldRegisterNavigation());
    }

    public function test_register_is_idempotent_and_load_from_compiled_modules_uses_metadata_only(): void
    {
        $registry = new PanelContributionRegistry;
        $contribution = new PanelContribution(moduleId: 'acme/idempotent');
        $registry->register($contribution)->register($contribution);
        self::assertCount(1, $registry->contributionsForModule('acme/idempotent'));

        $descriptor = new ModuleDescriptor(
            name: 'acme/compiled',
            class: 'NonExistent\\ShouldNeverBeInstantiated',
            source: DiscoverySource::Official,
            version: '1.0.0',
            tablePrefix: 'acm',
            facets: [WithPanelContributions::class],
            rawMetadata: [],
        );
        $compiled = new CompiledModules(
            schemaVersion: CompiledModules::SCHEMA_VERSION,
            stateEpoch: 1,
            containsClosures: false,
            discoveryOrder: [],
            modules: [$descriptor],
            routeTable: [],
            permissionTable: [],
            blockTable: [],
            slotTable: [],
            operationTable: [],
            facetIndex: [],
            extenderBindings: [],
        );
        $registry->loadFromCompiledModules($compiled);
        self::assertSame([], $registry->contributionsForModule('acme/compiled'));
    }

    public function test_surface_feature_index_covers_all_surface_types_panel_scoping_and_first_wins(): void
    {
        $resource = 'Acme\\Filament\\SampleResource';
        $page = 'Acme\\Filament\\SamplePage';
        $widget = 'Acme\\Filament\\SampleWidget';
        $cluster = 'Acme\\Filament\\SampleCluster';
        $unregistered = 'Acme\\Filament\\UnregisteredPage';
        $alwaysOn = 'Acme\\Filament\\AlwaysOnPage';
        $sharedSurface = 'Acme\\Filament\\SharedSurfacePage';

        /** @var class-string $resource */
        /** @var class-string $page */
        /** @var class-string $widget */
        /** @var class-string $cluster */
        /** @var class-string $alwaysOn */
        /** @var class-string $sharedSurface */
        $registry = (new PanelContributionRegistry)
            ->register(new PanelContribution(
                moduleId: 'acme/first',
                resources: [$resource],
                pages: [$page],
                widgets: [$widget],
                clusters: [$cluster],
                requiredFeature: 'alpha',
                panels: ['admin'],
            ))
            ->register(new PanelContribution(
                moduleId: 'acme/second-beta',
                pages: [$page],
                requiredFeature: 'beta',
                panels: ['admin'],
            ))
            ->register(new PanelContribution(
                moduleId: 'acme/third-null',
                pages: [$page],
                requiredFeature: null,
                panels: ['admin'],
            ))
            ->register(new PanelContribution(
                moduleId: 'acme/always-on-first',
                pages: [$alwaysOn],
                requiredFeature: null,
                panels: ['admin'],
            ))
            ->register(new PanelContribution(
                moduleId: 'acme/always-on-second',
                pages: [$alwaysOn],
                requiredFeature: 'beta',
                panels: ['admin'],
            ))
            ->register(new PanelContribution(
                moduleId: 'acme/shared-admin',
                pages: [$sharedSurface],
                requiredFeature: 'alpha',
                panels: ['admin'],
            ))
            ->register(new PanelContribution(
                moduleId: 'acme/shared-internal',
                pages: [$sharedSurface],
                requiredFeature: 'beta',
                panels: ['internal'],
            ));

        // Unregistered classes remain enabled.
        self::assertTrue($registry->isSurfaceFeatureEnabled($unregistered));
        self::assertTrue($registry->isSurfaceFeatureEnabled($unregistered, 'admin'));

        // All four surface kinds gated on 'admin'; unaffected on 'internal'.
        self::assertFalse($registry->isSurfaceFeatureEnabled($resource));
        self::assertFalse($registry->isSurfaceFeatureEnabled($page, 'admin'));
        self::assertFalse($registry->isSurfaceFeatureEnabled($widget, 'admin'));
        self::assertFalse($registry->isSurfaceFeatureEnabled($cluster, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled($page, 'internal'));

        // First-wins: 'alpha' wins over later 'beta' and null registrations for $page.
        $registry->overrideFeatures(['beta']);
        self::assertFalse($registry->isSurfaceFeatureEnabled($page, 'admin'));
        self::assertFalse($registry->isSurfaceFeatureEnabled($sharedSurface, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled($sharedSurface, 'internal'));

        // First-wins: null wins over later 'beta' registration for $alwaysOn.
        $registry->overrideFeatures([]);
        self::assertTrue($registry->isSurfaceFeatureEnabled($alwaysOn, 'admin'));

        $registry->overrideFeatures(['alpha']);
        self::assertTrue($registry->isSurfaceFeatureEnabled($resource, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled($page, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled($widget, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled($cluster, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled($sharedSurface, 'admin'));
        self::assertFalse($registry->isSurfaceFeatureEnabled($sharedSurface, 'internal'));

        // Octane reset clears overrides while keeping surface feature index intact.
        $registry->reset();
        self::assertFalse($registry->isSurfaceFeatureEnabled($page, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled($alwaysOn, 'admin'));
        self::assertFalse($registry->isSurfaceFeatureEnabled($sharedSurface, 'internal'));
    }

    private static function makePackmanPlugin(string $guardPanel): PackmanFilamentPlugin
    {
        $ref = new \ReflectionClass(FilamentOptions::class);
        $options = $ref->newInstanceWithoutConstructor();
        foreach ([
            'guardPanel' => $guardPanel,
            'enforce' => true,
            'abilities' => [],
            'abilityAliases' => [],
            'exclude' => ['resources' => [], 'pages' => [], 'widgets' => []],
            'persistentMiddleware' => [],
            'resources' => [],
        ] as $prop => $value) {
            if ($ref->hasProperty($prop)) {
                $ref->getProperty($prop)->setValue($options, $value);
            }
        }

        return new PackmanFilamentPlugin($options);
    }
}

final class FirstMultiProvider implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'vendor/multi',
            resources: [ExtensionResource::class],
            pages: [DoctorPage::class],
            settings: [new SettingsContribution(key: 'multi.first', category: 'multi', label: 'First')],
            slots: [new SlotContribution(slot: 'content.document.form.tabs', component: 'FirstTab', priority: 10)],
            navItems: [new NavItemContribution(id: 'multi.one', groupId: 'content', labelKey: 'multi::one', target: NavTarget::spa('/multi/1'))],
        );
    }
}

final class SecondMultiProvider implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'vendor/multi',
            pages: [MediaLibraryPage::class],
            settings: [new SettingsContribution(key: 'multi.second', category: 'multi', label: 'Second')],
            slots: [new SlotContribution(slot: 'content.document.form.tabs', component: 'SecondTab', priority: 20)],
            navItems: [new NavItemContribution(id: 'multi.two', groupId: 'content', labelKey: 'multi::two', target: NavTarget::spa('/multi/2'))],
        );
    }
}

final class AllowAllSurfaceGate implements FilamentSurfaceGate
{
    public int $calls = 0;

    public function authorizeResource(string $resource, string|UnitEnum $action, ?Model $record, FilamentPanelPlugin $plugin): Response
    {
        $this->calls++;

        return Response::allow();
    }

    public function authorizeRelationManager(string $relationManager, string|UnitEnum $action, ?Model $record, FilamentPanelPlugin $plugin, ?Closure $otherwise = null): Response
    {
        return Response::allow();
    }

    public function authorizePage(string $page, FilamentPanelPlugin $plugin, ?Closure $otherwise = null): Response
    {
        $this->calls++;

        return Response::allow();
    }

    public function authorizeWidget(string $widget, FilamentPanelPlugin $plugin, ?Closure $otherwise = null): Response
    {
        $this->calls++;

        return Response::allow();
    }

    public function scopeVisibleQuery(string $resource, Builder $query, FilamentPanelPlugin $plugin): Builder
    {
        return $query;
    }

    public function beforeGate(?object $user, string $ability, array $arguments, FilamentPanelPlugin $plugin): ?bool
    {
        return null;
    }

    public function resolveRelationAbility(string $relationManager, FilamentPanelPlugin $plugin): ?string
    {
        return null;
    }

    public function canExport(FilamentPanelPlugin $plugin): bool
    {
        return true;
    }
}

final class CompiledOnlyPanelModule implements WithPanelContributions
{
    public function manifest(): never
    {
        throw new \LogicException('A compiled module must not need its manifest at runtime.');
    }

    public function panelContributions(): never
    {
        throw new \LogicException('The compiled registry already contains these contributions.');
    }
}
