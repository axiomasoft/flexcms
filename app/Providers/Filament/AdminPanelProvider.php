<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Widgets\SiteOverviewWidget;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\FilamentDefinitions;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use FlexCMS\AdminKit\AdminKitServiceProvider;
use FlexCMS\AdminKit\Http\Middleware\ApplySitePanelColors;
use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Panels\Http\Middleware\UsePanelSessionCookie;
use FlexCMS\Panels\Pages\FlexDashboard;
use FlexCMS\Panels\Pages\SettingsOverviewPage;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Panels\Search\FlexGlobalSearchProvider;
use FlexCMS\Panels\Support\ThemeplyOklchPalette;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Packman\Filament\PackmanFilamentPlugin;

final class AdminPanelProvider extends PanelProvider
{
    public function register(): void
    {
        parent::register();

        if (class_exists(AdminKitServiceProvider::class)) {
            $this->app->register(AdminKitServiceProvider::class);
        }
    }

    public function panel(Panel $panel): Panel
    {
        return self::configurePanel(
            $panel
                ->default()
                ->id('admin')
                ->path('admin'),
        );
    }

    /**
     * Configures the unified Filament 5 FlexCMS `/admin` panel with both
     * `PackmanFilamentPlugin::enforce(true)` and `AzGuardPlugin::enforce(true)`.
     */
    public static function configurePanel(Panel $panel): Panel
    {
        $brandName = 'FlexCMS';
        $primaryColor = null;

        if (function_exists('config') && app()->bound('config')) {
            $configured = config('flexcms.brand_name', 'FlexCMS');
            if (is_string($configured) && $configured !== '') {
                $brandName = $configured;
            }
            $configuredColor = config('flexcms.brand_color');
            if (is_string($configuredColor) && $configuredColor !== '') {
                $primaryColor = $configuredColor;
            }
        }

        $panel = $panel
            ->default()
            ->brandName($brandName)
            ->authGuard(StaffUser::AUTH_GUARD)
            ->strictAuthorization()
            ->colors(ThemeplyOklchPalette::colors($primaryColor))
            ->globalSearch(FlexGlobalSearchProvider::class)
            ->databaseNotifications()
            ->login()
            ->discoverClusters(
                in: dirname(__DIR__, 3).'/core/panels/src/Clusters',
                for: 'FlexCMS\\Panels\\Clusters',
            )
            ->pages([
                FlexDashboard::class,
                SettingsOverviewPage::class,
            ])
            ->widgets([
                SiteOverviewWidget::class,
            ])
            ->middleware([
                UsePanelSessionCookie::class,
                ApplySitePanelColors::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);

        if (app()->bound(PanelContributionRegistry::class)) {
            app(PanelContributionRegistry::class)->applyToPanel($panel);
        }

        $panel->navigationGroups(self::navigationGroups($panel->getId()));

        $panel->plugins([
            PackmanFilamentPlugin::make()
                ->guardPanel('admin')
                ->enforce(true),
            AzGuardPlugin::make()
                ->guardPanel('admin')
                ->enforce(true)
                ->definitions(FilamentDefinitions::Resources)
                ->navigationGroup(NavigationRegistry::GROUP_ACCESS)
                ->resources(
                    roles: true,
                    roleGrants: true,
                    permissionGrants: true,
                    permissions: true,
                    panels: true,
                    doctor: true,
                ),
        ]);

        return $panel;
    }

    /** @return array<string, NavigationGroup> */
    public static function navigationGroups(?string $panelId = null): array
    {
        $targetPanel = $panelId ?? 'admin';
        $registry = NavigationRegistry::withCoreGroups();

        if (function_exists('app') && app()->bound(NavigationRegistry::class)) {
            foreach (app(NavigationRegistry::class)->groups($targetPanel) as $group) {
                $registry->registerGroup($group);
            }
        }

        if (function_exists('app') && app()->bound(PanelContributionRegistry::class)) {
            foreach (app(PanelContributionRegistry::class)->navigationForPanel($targetPanel)->groups() as $group) {
                $registry->registerGroup($group);
            }
        }

        return $registry->filamentNavigationGroups();
    }
}
