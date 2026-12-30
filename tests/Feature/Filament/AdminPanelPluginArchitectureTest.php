<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\SiteOverviewWidget;
use App\Providers\Filament\AdminPanelProvider;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Concerns\AuthorizesPage;
use AzGuard\Filament\Concerns\AuthorizesResource;
use AzGuard\Filament\Concerns\AuthorizesWidget;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use FlexChat\Filament\ChatPanelContribution;
use FlexChat\Filament\ChatSpaceResource;
use FlexCMS\Content\Filament\BlueprintsPage;
use FlexCMS\Content\Filament\ContentPanelContribution;
use FlexCMS\Content\Filament\MenusPage;
use FlexCMS\Content\Filament\PageEditorPage;
use FlexCMS\Content\Filament\PageResource;
use FlexCMS\Content\Filament\PagesPage;
use FlexCMS\Content\Filament\SectionsPage;
use FlexCMS\Extensions\Filament\ExtensionResource;
use FlexCMS\Extensions\Filament\ExtensionsPage;
use FlexCMS\Extensions\Filament\ExtensionsPanelContribution;
use FlexCMS\Forms\Filament\FormResource;
use FlexCMS\Forms\Filament\FormsPanelContribution;
use FlexCMS\Forms\Filament\SubmissionResource;
use FlexCMS\Media\Filament\MediaLibraryPage;
use FlexCMS\Media\Filament\MediaPanelContribution;
use FlexCMS\Panels\Clusters\DeveloperCluster;
use FlexCMS\Panels\Clusters\SettingsCluster;
use FlexCMS\Panels\Data\NavGroupContribution;
use FlexCMS\Panels\Data\PanelContribution;
use FlexCMS\Panels\Pages\FlexDashboard;
use FlexCMS\Panels\Pages\SettingsOverviewPage;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Publication\Filament\Clusters\PublicationCluster;
use FlexCMS\Publication\Filament\PublicationPage;
use FlexCMS\Publication\Filament\PublicationPanelContribution;
use FlexCMS\Publication\Filament\RedirectResource;
use FlexCMS\Publication\Filament\RedirectsPage;
use FlexCMS\Site\Filament\SitePanelContribution;
use FlexCMS\System\Filament\DoctorPage;
use FlexCMS\System\Filament\RecoveryPage;
use FlexCMS\System\Filament\SystemPanelContribution;
use FlexCMS\System\Filament\UpdatesPage;
use FlexStore\Core\Filament\CatalogResource;
use FlexStore\Core\Filament\OrderResource;
use FlexStore\Core\Filament\StoreCorePanelContribution;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\PackmanFilamentPlugin;
use PHPUnit\Framework\TestCase;

final class AdminPanelPluginArchitectureTest extends TestCase
{
    private ?Application $app = null;

    private function app(): Application
    {
        if (! $this->app instanceof Application) {
            throw new \LogicException('Application not initialized.');
        }

        return $this->app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Application(dirname(__DIR__, 3));
        $this->app = $app;
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $app->singleton('files', static fn (): Filesystem => new Filesystem);
        $app->singleton('config', static fn (): Repository => new Repository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
            'flexcms' => ['brand_name' => 'FlexCMS'],
            'packman-filament' => [],
            'azguard-filament' => [],
        ]));
        $app->singleton(PackmanFilamentPlugin::class, static function (): PackmanFilamentPlugin {
            $ref = new \ReflectionClass(FilamentOptions::class);
            $options = $ref->newInstanceWithoutConstructor();
            foreach ([
                'guardPanel' => null,
                'enforce' => false,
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
        });
        $app->singleton(AzGuardPlugin::class, fn (): AzGuardPlugin => new AzGuardPlugin($this->app()['config']));
    }

    protected function tearDown(): void
    {
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_panel_contribution_registry_isolates_cms_from_optional_modules(): void
    {
        $registry = new PanelContributionRegistry;
        $registry->register(SitePanelContribution::contribution());
        $registry->register(ContentPanelContribution::contribution());
        $registry->register(PublicationPanelContribution::contribution());
        $registry->register(MediaPanelContribution::contribution());
        $registry->register(ExtensionsPanelContribution::contribution());
        $registry->register(SystemPanelContribution::contribution());
        $registry->register(FormsPanelContribution::contribution());
        $registry->register(StoreCorePanelContribution::contribution());
        $registry->register(ChatPanelContribution::contribution());

        $activeIds = array_map(static fn (PanelContribution $c): string => $c->moduleId, $registry->activeContributions());
        self::assertSame([
            'flexcms/site',
            'flexcms/content',
            'flexcms/publication',
            'flexcms/media',
            'flexcms/extensions',
            'flexcms/system',
        ], $activeIds);

        $registry->enableFeature('forms')->enableFeature('store')->enableFeature('chat');
        $fullIds = array_map(static fn (PanelContribution $c): string => $c->moduleId, $registry->activeContributions());
        self::assertContains('flexcms/forms', $fullIds);
        self::assertContains('flexstore/store-core', $fullIds);
        self::assertContains('flexchat/chat', $fullIds);
    }

    public function test_every_surface_uses_azguard_concerns_and_keeps_methods(): void
    {
        /** @var list<class-string> $pages */
        $pages = [
            FlexDashboard::class,
            SettingsOverviewPage::class,
            PagesPage::class,
            PageEditorPage::class,
            MenusPage::class,
            SectionsPage::class,
            BlueprintsPage::class,
            PublicationPage::class,
            RedirectsPage::class,
            MediaLibraryPage::class,
            ExtensionsPage::class,
            DoctorPage::class,
            UpdatesPage::class,
            RecoveryPage::class,
        ];

        foreach ($pages as $pageClass) {
            self::assertTrue(is_subclass_of($pageClass, Page::class), "{$pageClass} must extend Filament Page.");
            self::assertArrayHasKey(AuthorizesPage::class, class_uses_recursive($pageClass), "{$pageClass} must use AzGuard AuthorizesPage.");
            $method = new \ReflectionMethod($pageClass, 'canAccess');
            self::assertNotSame(
                (new \ReflectionClass($pageClass))->getFileName(),
                $method->getFileName(),
                "{$pageClass} must not override AuthorizesPage::canAccess().",
            );
        }

        /** @var list<class-string> $resources */
        $resources = [
            PageResource::class,
            RedirectResource::class,
            FormResource::class,
            SubmissionResource::class,
            ExtensionResource::class,
            CatalogResource::class,
            OrderResource::class,
            ChatSpaceResource::class,
        ];

        foreach ($resources as $resourceClass) {
            self::assertTrue(is_subclass_of($resourceClass, Resource::class), "{$resourceClass} must extend Filament Resource.");
            self::assertArrayHasKey(AuthorizesResource::class, class_uses_recursive($resourceClass), "{$resourceClass} must use AzGuard AuthorizesResource.");
        }

        self::assertArrayHasKey(AuthorizesWidget::class, class_uses_recursive(SiteOverviewWidget::class));
        self::assertSame(NavigationRegistry::GROUP_SYSTEM, ExtensionResource::getNavigationGroup());
        self::assertSame(NavigationRegistry::GROUP_SYSTEM, ExtensionsPage::getNavigationGroup());
    }

    public function test_admin_panel_provider_enables_both_packman_and_azguard_enforce_true(): void
    {
        $registry = new PanelContributionRegistry;
        $registry->register(SitePanelContribution::contribution());
        $registry->register(ContentPanelContribution::contribution());
        $registry->register(PublicationPanelContribution::contribution());
        $registry->register(MediaPanelContribution::contribution());
        $registry->register(ExtensionsPanelContribution::contribution());
        $registry->register(SystemPanelContribution::contribution());
        $this->app()->instance(PanelContributionRegistry::class, $registry);

        $panel = AdminPanelProvider::configurePanel(Panel::make()->id('admin')->path('admin'));

        self::assertTrue($panel->hasLogin());
        self::assertTrue($panel->hasPlugin(PackmanFilamentPlugin::ID));
        self::assertTrue($panel->hasPlugin(AzGuardPlugin::ID));
        self::assertSame('staff', $panel->getAuthGuard());
        self::assertTrue($panel->isAuthorizationStrict());

        $packman = $panel->getPlugin(PackmanFilamentPlugin::ID);
        self::assertInstanceOf(PackmanFilamentPlugin::class, $packman);
        self::assertSame('admin', $packman->getGuardPanel());
        self::assertTrue($packman->isEnforced());

        $azguard = $panel->getPlugin(AzGuardPlugin::ID);
        self::assertInstanceOf(AzGuardPlugin::class, $azguard);
        self::assertSame('admin', $azguard->getGuardPanel());
        self::assertTrue($azguard->isEnforced());
        self::assertSame(NavigationRegistry::GROUP_ACCESS, $azguard->getNavigationGroup());
        foreach (['roles', 'role_grants', 'permission_grants', 'permissions', 'panels', 'doctor'] as $editor) {
            self::assertTrue($azguard->hasEditor($editor), "Expected AzGuard editor '{$editor}' to be enabled.");
        }

        $registeredGroups = $panel->getNavigationGroups();
        self::assertSame(
            [
                NavigationRegistry::GROUP_CONTENT,
                NavigationRegistry::GROUP_STORE,
                NavigationRegistry::GROUP_COMMUNICATIONS,
                NavigationRegistry::GROUP_ACCESS,
                NavigationRegistry::GROUP_SYSTEM,
            ],
            array_keys($registeredGroups),
        );

        $groups = array_map(
            static function (NavigationGroup|string $group): string {
                if ($group instanceof NavigationGroup) {
                    $label = $group->getLabel();

                    return is_string($label) ? $label : '';
                }

                return $group;
            },
            array_values($registeredGroups),
        );
        self::assertSame(
            ['Content', 'Store', 'Communications', 'Access', 'System'],
            $groups,
        );

        self::assertContains(FlexDashboard::class, $panel->getPages());
        self::assertContains(SettingsOverviewPage::class, $panel->getPages());
        self::assertContains(SiteOverviewWidget::class, $panel->getWidgets());
        self::assertContains(SettingsCluster::class, $panel->getClusters());
        self::assertContains(DeveloperCluster::class, $panel->getClusters());
        self::assertContains(PublicationCluster::class, $panel->getClusters());
    }

    public function test_internal_panel_nav_group_does_not_leak_into_admin_panel(): void
    {
        $navigation = NavigationRegistry::withCoreGroups();
        $registry = new PanelContributionRegistry(navigation: $navigation);
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/internal-only',
            panels: ['internal'],
            navGroups: [new NavGroupContribution(
                id: 'internal-ops',
                labelKey: 'internal::nav.ops',
                fallbackLabel: 'Internal Ops',
                after: NavigationRegistry::GROUP_CONTENT,
            )],
        ));
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/admin-extra',
            panels: ['admin'],
            navGroups: [new NavGroupContribution(
                id: 'admin-extra',
                labelKey: 'admin::nav.extra',
                fallbackLabel: 'Admin Extra',
                after: NavigationRegistry::GROUP_CONTENT,
            )],
        ));

        $this->app()->instance(NavigationRegistry::class, $navigation);
        $this->app()->instance(PanelContributionRegistry::class, $registry);

        $adminGroups = AdminPanelProvider::navigationGroups('admin');
        self::assertArrayHasKey('admin-extra', $adminGroups);
        self::assertArrayNotHasKey('internal-ops', $adminGroups);

        $panel = AdminPanelProvider::configurePanel(Panel::make()->id('admin')->path('admin'));
        $configuredGroups = $panel->getNavigationGroups();
        self::assertArrayHasKey('admin-extra', $configuredGroups);
        self::assertArrayNotHasKey('internal-ops', $configuredGroups);

        $internalGroups = AdminPanelProvider::navigationGroups('internal');
        self::assertArrayHasKey('internal-ops', $internalGroups);
        self::assertArrayNotHasKey('admin-extra', $internalGroups);
    }
}
