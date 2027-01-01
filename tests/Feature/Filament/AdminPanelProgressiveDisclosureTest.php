<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Providers\Filament\AdminPanelProvider;
use Filament\Navigation\NavigationItem;
use Flex\Chat\Filament\ChatPanelContribution;
use Flex\Chat\Filament\ChatSpaceResource;
use Flex\Content\Filament\ContentPanelContribution;
use Flex\Extensions\Filament\ExtensionsPanelContribution;
use Flex\Forms\Filament\FormResource;
use Flex\Forms\Filament\FormsPanelContribution;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Media\Filament\MediaPanelContribution;
use Flex\Panels\Data\NavGroupContribution;
use Flex\Panels\Data\NavItemContribution;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\Filament\PublicationPanelContribution;
use Flex\Seo\Admin\SeoPanelContribution;
use Flex\Site\Filament\SitePanelContribution;
use Flex\System\Filament\SystemPanelContribution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;

final class AdminPanelProgressiveDisclosureTest extends AssembledAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('site_sites')->where('site_id', $this->siteId)->update([
            'account_id' => $this->installationId,
        ]);
        DB::table('site_bindings')->insert([
            'installation_id' => $this->installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $this->siteId,
            'host' => 'main.example.test',
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => now(),
        ]);
        $this->enterSite($this->siteId);
    }

    public function test_admin_panel_groups_come_from_the_shared_navigation_registry(): void
    {
        $navigation = $this->app->make(NavigationRegistry::class);
        $registry = $this->app->make(PanelContributionRegistry::class);

        self::assertSame($navigation, $registry->navigation());

        $registry->register(new PanelContribution(
            moduleId: 'flexcms/test-admin-group',
            panels: ['admin'],
            navGroups: [new NavGroupContribution(
                id: 'admin-probe-group',
                labelKey: 'admin::nav.probe',
                fallbackLabel: 'Admin Probe',
                after: NavigationRegistry::GROUP_CONTENT,
            )],
        ));
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/test-internal-group',
            panels: ['internal'],
            navGroups: [new NavGroupContribution(
                id: 'internal-probe-group',
                labelKey: 'internal::nav.probe',
                fallbackLabel: 'Internal Probe',
                after: NavigationRegistry::GROUP_CONTENT,
            )],
        ));

        $adminGroups = AdminPanelProvider::navigationGroups('admin');
        self::assertArrayHasKey('admin-probe-group', $adminGroups);
        self::assertArrayNotHasKey('internal-probe-group', $adminGroups);
        self::assertSame(
            array_keys($navigation->filamentNavigationGroups('admin')),
            array_keys($adminGroups),
        );
    }

    public function test_minimal_single_site_cms_hides_switchers_and_optional_surfaces(): void
    {
        $registry = $this->registerStandardContributions();
        $registry->overrideFeatures([]);

        self::assertFalse($registry->shouldShowSiteSwitcher());
        self::assertFalse($registry->shouldShowLocaleSwitcher());

        $activeModules = array_map(
            static fn (PanelContribution $c): string => $c->moduleId,
            $registry->activeContributions('admin'),
        );
        self::assertNotContains('flexcms/forms', $activeModules);
        self::assertNotContains('flexcms/chat', $activeModules);
        self::assertFalse($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));
        self::assertFalse($registry->isSurfaceFeatureEnabled(ChatSpaceResource::class, 'admin'));
    }

    public function test_filament_navigation_items_toggle_dynamically_by_feature_and_panel(): void
    {
        $registry = $this->registerStandardContributions();
        $registry->overrideFeatures([]);
        $navigation = $this->app->make(NavigationRegistry::class);

        $registry->register(new PanelContribution(
            moduleId: 'flexcms/probe-core-nav',
            panels: ['admin'],
            navItems: [new NavItemContribution(
                id: 'probe.core',
                groupId: NavigationRegistry::GROUP_CONTENT,
                labelKey: 'probe::core',
                target: NavTarget::url('/admin/pages'),
                fallbackLabel: 'Core Item',
            )],
        ));
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/probe-item-feature',
            panels: ['admin'],
            navItems: [new NavItemContribution(
                id: 'probe.forms',
                groupId: NavigationRegistry::GROUP_COMMUNICATIONS,
                labelKey: 'probe::forms',
                target: NavTarget::url('/admin/forms'),
                fallbackLabel: 'Forms Item',
                requiredFeature: 'forms',
            )],
        ));
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/probe-module-feature',
            requiredFeature: 'chat',
            panels: ['admin'],
            navItems: [new NavItemContribution(
                id: 'probe.chat',
                groupId: NavigationRegistry::GROUP_COMMUNICATIONS,
                labelKey: 'probe::chat',
                target: NavTarget::url('/admin/chat'),
                fallbackLabel: 'Chat Item',
            )],
        ));
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/probe-internal-nav',
            panels: ['internal'],
            navItems: [new NavItemContribution(
                id: 'probe.internal',
                groupId: NavigationRegistry::GROUP_SYSTEM,
                labelKey: 'probe::internal',
                target: NavTarget::url('/internal/ops'),
                fallbackLabel: 'Internal Item',
            )],
        ));

        $items = $this->indexNavigationItems($navigation->filamentNavigationItems('admin'));

        self::assertArrayHasKey('Core Item', $items);
        self::assertArrayHasKey('Forms Item', $items);
        self::assertArrayHasKey('Chat Item', $items);
        self::assertArrayNotHasKey('Internal Item', $items);

        self::assertTrue($items['Core Item']->isVisible());
        self::assertFalse($items['Forms Item']->isVisible());
        self::assertFalse($items['Chat Item']->isVisible());

        // Enabling sites, locales, and optional features updates the SAME NavigationItem instances.
        $registry
            ->setActiveSitesCount(2)
            ->setActiveLocalesCount(2)
            ->overrideFeatures(['forms', 'chat']);

        self::assertTrue($registry->shouldShowSiteSwitcher());
        self::assertTrue($registry->shouldShowLocaleSwitcher());
        self::assertTrue($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled(ChatSpaceResource::class, 'admin'));
        self::assertTrue($items['Forms Item']->isVisible());
        self::assertTrue($items['Chat Item']->isVisible());

        // Octane reset clears per-request overrides back to installed features.
        $registry->reset();
        self::assertFalse($registry->shouldShowSiteSwitcher());
        self::assertFalse($registry->shouldShowLocaleSwitcher());
    }

    public function test_seo_navigation_item_is_hidden_without_permission_and_visible_for_site_owner(): void
    {
        $registry = $this->app->make(PanelContributionRegistry::class);
        $registry->register(SeoPanelContribution::contribution());
        $navigation = $this->app->make(NavigationRegistry::class);

        $items = $this->indexNavigationItems($navigation->filamentNavigationItems('admin'));
        self::assertArrayHasKey('Overview', $items);
        self::assertFalse($items['Overview']->isVisible());

        $staff = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        self::assertTrue($items['Overview']->isVisible());
    }

    public function test_surface_feature_index_enforces_first_wins_and_panel_scope_on_assembled_app(): void
    {
        $registry = $this->registerStandardContributions();
        $registry->overrideFeatures([]);

        // Register a duplicate contribution for FormResource with a different feature and null;
        // the original 'forms' requirement from FormsPanelContribution must win.
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/forms-duplicate-beta',
            resources: [FormResource::class],
            requiredFeature: 'other-feature',
            panels: ['admin'],
        ));
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/forms-duplicate-null',
            resources: [FormResource::class],
            requiredFeature: null,
            panels: ['admin'],
        ));

        self::assertFalse($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));
        self::assertTrue($registry->isSurfaceFeatureEnabled(FormResource::class, 'internal'));

        $registry->overrideFeatures(['other-feature']);
        self::assertFalse($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));

        $registry->overrideFeatures(['forms']);
        self::assertTrue($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));

        $registry->reset();
        self::assertTrue($registry->isSurfaceFeatureEnabled(FormResource::class, 'admin'));
    }

    private function registerStandardContributions(): PanelContributionRegistry
    {
        return $this->app->make(PanelContributionRegistry::class)
            ->register(SitePanelContribution::contribution())
            ->register(ContentPanelContribution::contribution())
            ->register(PublicationPanelContribution::contribution())
            ->register(MediaPanelContribution::contribution())
            ->register(ExtensionsPanelContribution::contribution())
            ->register(SystemPanelContribution::contribution())
            ->register(FormsPanelContribution::contribution())
            ->register(ChatPanelContribution::contribution());
    }

    /**
     * @param  list<NavigationItem>  $items
     * @return array<string, NavigationItem>
     */
    private function indexNavigationItems(array $items): array
    {
        $indexed = [];
        foreach ($items as $item) {
            $label = $item->getLabel();
            self::assertIsString($label);
            $indexed[$label] = $item;
        }

        return $indexed;
    }
}
