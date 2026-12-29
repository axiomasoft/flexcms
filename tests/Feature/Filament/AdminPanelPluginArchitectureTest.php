<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\SiteOverviewWidget;
use App\Providers\Filament\AdminPanelProvider;
use AzGuard\Contracts\Panels\PanelRegistry as AzGuardPanelRegistry;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Panels\Panel as AzGuardPanel;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\Data\PhysicalBinding;
use Filament\Contracts\Plugin;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Widgets\StatsOverviewWidget;
use FlexCMS\Chat\Filament\ChatFilamentPlugin;
use FlexCMS\Chat\Filament\ChatSpacesPage;
use FlexCMS\Content\Filament\ContentFilamentPlugin;
use FlexCMS\Content\Filament\MenusPage;
use FlexCMS\Content\Filament\PageEditorPage;
use FlexCMS\Content\Filament\PagesPage;
use FlexCMS\Extensions\Filament\ExtensionsFilamentPlugin;
use FlexCMS\Extensions\Filament\ExtensionsPage;
use FlexCMS\Forms\Filament\FormsFilamentPlugin;
use FlexCMS\Forms\Filament\InboxPage;
use FlexCMS\MediaPublication\Filament\MediaFilamentPlugin;
use FlexCMS\MediaPublication\Filament\MediaLibraryPage;
use FlexCMS\Publication\Filament\PublicationFilamentPlugin;
use FlexCMS\Publication\Filament\PublicationPage;
use FlexCMS\Publication\Filament\RedirectsPage;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use FlexCMS\Sites\Admin\CmsFilamentSurfaceGate;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\Admin\EditorsPage;
use FlexCMS\Sites\Admin\SiteSettingsPage;
use FlexCMS\Sites\Admin\SitesFilamentPlugin;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\SiteScope;
use FlexStore\Storefront\Filament\StoreCatalogPage;
use FlexStore\Storefront\Filament\StorefrontFilamentPlugin;
use FlexStore\Storefront\Filament\StoreOrdersPage;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use Packman\Filament\Concerns\Authorization\AuthorizesWidget;
use Packman\Filament\Contracts\FilamentSurfaceGate;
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

        $app->singleton('config', static fn (): Repository => new Repository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
            'flexcms' => ['brand_name' => 'FlexCMS'],
            'packman-filament' => [],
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
                    $p = $ref->getProperty($prop);
                    $p->setValue($options, $value);
                }
            }

            return new PackmanFilamentPlugin($options);
        });
    }

    protected function tearDown(): void
    {
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_plugin_registry_isolates_cms_from_optional_storefront_and_chat(): void
    {
        $registry = new AdminPanelPluginRegistry;
        $registry->register('admin', SitesFilamentPlugin::make());
        $registry->register('admin', ContentFilamentPlugin::make());
        $registry->register('admin', PublicationFilamentPlugin::make());
        $registry->register('admin', MediaFilamentPlugin::make());
        $registry->register('admin', FormsFilamentPlugin::make());
        $registry->register('admin', ExtensionsFilamentPlugin::make());
        // Duplicate registration is ignored cleanly.
        $registry->register('admin', static fn (): Plugin => SitesFilamentPlugin::make(), SitesFilamentPlugin::ID);

        self::assertSame(
            ['sites', 'content', 'publication', 'media', 'forms', 'extensions'],
            $registry->pluginIds('admin'),
        );
        self::assertFalse($registry->has('admin', StorefrontFilamentPlugin::ID));
        self::assertFalse($registry->has('admin', ChatFilamentPlugin::ID));
        self::assertSame([], $registry->forPanel('other'));

        $registry->register('admin', StorefrontFilamentPlugin::make());
        $registry->register('admin', ChatFilamentPlugin::make());
        self::assertTrue($registry->has('admin', StorefrontFilamentPlugin::ID));
        self::assertTrue($registry->has('admin', ChatFilamentPlugin::ID));
    }

    public function test_every_plugin_registers_real_authorized_filament5_pages_and_widgets(): void
    {
        /** @var list<class-string> $pages */
        $pages = [
            Dashboard::class,
            EditorsPage::class,
            PagesPage::class,
            PageEditorPage::class,
            PublicationPage::class,
            MediaLibraryPage::class,
            InboxPage::class,
            ExtensionsPage::class,
            StoreCatalogPage::class,
            StoreOrdersPage::class,
            ChatSpacesPage::class,
        ];

        foreach ($pages as $pageClass) {
            self::assertTrue(is_subclass_of($pageClass, Page::class), "{$pageClass} must extend Filament Page.");
            self::assertTrue(is_a($pageClass, RequiresSiteRight::class, true), "{$pageClass} must declare RequiresSiteRight.");
            $traits = class_uses_recursive($pageClass);
            self::assertArrayHasKey(AuthorizesPage::class, $traits, "{$pageClass} must use AuthorizesPage.");
            $method = new \ReflectionMethod($pageClass, 'canAccess');
            self::assertNotSame(
                (new \ReflectionClass($pageClass))->getFileName(),
                $method->getFileName(),
                "{$pageClass} must not override AuthorizesPage::canAccess().",
            );
        }

        /** @var class-string $widgetClass */
        $widgetClass = SiteOverviewWidget::class;
        self::assertTrue(is_subclass_of($widgetClass, StatsOverviewWidget::class));
        self::assertArrayHasKey(AuthorizesWidget::class, class_uses_recursive($widgetClass));
        self::assertTrue(is_a($widgetClass, RequiresSiteRight::class, true));

        $panel = Panel::make()->id('admin')->path('admin');
        foreach ([
            SitesFilamentPlugin::make(),
            ContentFilamentPlugin::make(),
            PublicationFilamentPlugin::make(),
            MediaFilamentPlugin::make(),
            FormsFilamentPlugin::make(),
            ExtensionsFilamentPlugin::make(),
            StorefrontFilamentPlugin::make(),
            ChatFilamentPlugin::make(),
        ] as $plugin) {
            self::assertInstanceOf(Plugin::class, $plugin);
            $plugin->register($panel);
        }

        self::assertSame([
            EditorsPage::class,
            SiteSettingsPage::class,
            PagesPage::class,
            PageEditorPage::class,
            MenusPage::class,
            PublicationPage::class,
            RedirectsPage::class,
            MediaLibraryPage::class,
            InboxPage::class,
            ExtensionsPage::class,
            StoreCatalogPage::class,
            StoreOrdersPage::class,
            ChatSpacesPage::class,
        ], $panel->getPages());
    }

    public function test_surface_gate_implements_contract_and_fails_closed(): void
    {
        $gate = new CmsFilamentSurfaceGate;
        self::assertInstanceOf(FilamentSurfaceGate::class, $gate);

        $plugin = $this->app()->make(PackmanFilamentPlugin::class)->guardPanel('admin')->enforce();

        // Missing SiteScope -> denied
        self::assertFalse($gate->authorizePage(PagesPage::class, $plugin)->allowed());
        self::assertFalse($gate->authorizeWidget(SiteOverviewWidget::class, $plugin)->allowed());
        self::assertFalse($gate->canExport($plugin));
        self::assertFalse($gate->beforeGate(null, 'read', [], $plugin));

        // Bound SiteScope but missing authenticated SiteUser -> denied
        $physical = new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', str_repeat('a', 64));
        $scope = new SiteScope('inst-1', 'acc-1', null, 'site-a', 'en', $physical, 1);
        $this->app()->instance(SiteScope::class, $scope);
        $authFactory = new class implements Factory, Guard
        {
            public ?Authenticatable $user = null;

            public function guard($name = null): Guard
            {
                return $this;
            }

            public function shouldUse($name): void {}

            public function check(): bool
            {
                return $this->user instanceof Authenticatable;
            }

            public function guest(): bool
            {
                return ! $this->user instanceof Authenticatable;
            }

            public function user(): ?Authenticatable
            {
                return $this->user;
            }

            public function id(): int|string|null
            {
                return $this->user?->getAuthIdentifier();
            }

            /** @param  array<array-key, mixed>  $credentials */
            public function validate(array $credentials = []): bool
            {
                return false;
            }

            public function hasUser(): bool
            {
                return $this->user instanceof Authenticatable;
            }

            public function setUser(Authenticatable $user): static
            {
                $this->user = $user;

                return $this;
            }
        };
        $this->app()->instance('auth', $authFactory);
        $this->app()->instance(Factory::class, $authFactory);

        $guestResponse = $gate->authorizePage(PagesPage::class, $plugin);
        self::assertFalse($guestResponse->allowed());
        self::assertSame('authentication_required', $guestResponse->code());

        // Cross-site SiteUser -> denied
        $foreignScope = new SiteScope('inst-1', 'acc-2', null, 'site-b', 'en', $physical, 1);
        $authFactory->user = new SiteUser($foreignScope, 'u-foreign', 1, 'hash');
        $crossSiteResponse = $gate->authorizePage(PagesPage::class, $plugin);
        self::assertFalse($crossSiteResponse->allowed());
        self::assertSame('tenant_mismatch', $crossSiteResponse->code());

        // Same-site SiteUser with denied right -> denied
        $siteUser = new SiteUser($scope, 'u-1', 1, 'hash');
        $authFactory->user = $siteUser;
        $this->app()->instance(AccessChecker::class, new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return $action === 'read';
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        });

        $this->app()->singleton(SiteAccessGuard::class);
        $response = $gate->authorizePage(PagesPage::class, $plugin);
        self::assertTrue($response->allowed(), 'Expected read access allowed, got: '.($response->message() ?? '').' ('.$response->code().')');
        self::assertFalse($gate->authorizePage(PublicationPage::class, $plugin)->allowed());
    }

    public function test_admin_panel_provider_wires_packman_login_groups_and_optional_az_guard(): void
    {
        $registry = new AdminPanelPluginRegistry;
        $registry->register('admin', SitesFilamentPlugin::make());
        $this->app()->instance(AdminPanelPluginRegistry::class, $registry);

        $panel = AdminPanelProvider::configurePanel(Panel::make()->id('admin')->path('admin'));

        self::assertTrue($panel->hasLogin());
        self::assertTrue($panel->hasPlugin(PackmanFilamentPlugin::ID));
        self::assertTrue($panel->hasPlugin(SitesFilamentPlugin::ID));
        self::assertFalse($panel->hasPlugin(AzGuardPlugin::ID));

        $packman = $panel->getPlugin(PackmanFilamentPlugin::ID);
        self::assertInstanceOf(PackmanFilamentPlugin::class, $packman);
        self::assertSame('admin', $packman->getGuardPanel());
        self::assertTrue($packman->isEnforced());

        $groups = array_map(
            static function (NavigationGroup|string $group): string {
                if ($group instanceof NavigationGroup) {
                    $label = $group->getLabel();

                    return is_string($label) ? $label : '';
                }

                return $group;
            },
            $panel->getNavigationGroups(),
        );
        self::assertSame(['Content', 'Site', 'Commerce', 'Communication', 'Extensions', 'Access'], $groups);
        self::assertContains(Dashboard::class, $panel->getPages());
        self::assertContains(SiteOverviewWidget::class, $panel->getWidgets());

        // When AzGuard's PanelRegistry is frozen with an 'admin' panel, both plugins coexist cleanly on guardPanel('admin').
        $azPanel = (new \ReflectionClass(AzGuardPanel::class))->newInstanceWithoutConstructor();
        $this->app()->instance(AzGuardPanelRegistry::class, new class($azPanel) implements AzGuardPanelRegistry
        {
            public function __construct(private AzGuardPanel $panel) {}

            public function get(string $id): AzGuardPanel
            {
                return $this->panel;
            }

            public function find(string $id): ?AzGuardPanel
            {
                return $id === 'admin' ? $this->panel : null;
            }

            public function all(): array
            {
                return ['admin' => $this->panel];
            }

            public function forModel(string $modelClass): array
            {
                return [];
            }

            public function defaultFor(string $modelClass): ?AzGuardPanel
            {
                return null;
            }

            public function register(string $providerClass): void {}

            public function replace(string $providerClass): void {}

            public function configure(string $id, \Closure $callback): void {}

            public function configureAll(\Closure $callback): void {}

            public function isFrozen(): bool
            {
                return true;
            }
        });
        $this->app()->singleton(AzGuardPlugin::class, fn (): AzGuardPlugin => new AzGuardPlugin($this->app()['config']));

        $panelWithAz = AdminPanelProvider::configurePanel(Panel::make()->id('admin')->path('admin'));
        self::assertTrue($panelWithAz->hasPlugin(PackmanFilamentPlugin::ID));
        self::assertTrue($panelWithAz->hasPlugin(AzGuardPlugin::ID));
        $azPlugin = $panelWithAz->getPlugin(AzGuardPlugin::ID);
        self::assertInstanceOf(AzGuardPlugin::class, $azPlugin);
        self::assertSame('admin', $azPlugin->getGuardPanel());
        self::assertFalse($azPlugin->isEnforced());
    }
}
