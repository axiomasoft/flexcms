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
use Flex\AdminKit\AdminKitServiceProvider;
use Flex\AdminKit\Data\PanelBrand;
use Flex\AdminKit\Http\Middleware\ApplySitePanelColors;
use Flex\Identity\Models\StaffUser;
use Flex\Panels\Http\Middleware\UsePanelSessionCookie;
use Flex\Panels\Pages\FlexDashboard;
use Flex\Panels\Pages\SettingsOverviewPage;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Search\FlexGlobalSearchProvider;
use Flex\Panels\Support\ThemeplyOklchPalette;
use Flex\Site\Http\TrustHostsMiddleware;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;
use Packman\Filament\PackmanFilamentPlugin;

final class AdminPanelProvider extends PanelProvider
{
    public function register(): void
    {
        parent::register();

        // In the CMS, Livewire serves the staff panel. Select its cookie before web
        // starts the session, including the first POST from the Filament login form.
        $config = $this->app->make(Repository::class);
        $this->app->booting(static function () use ($config): void {
            // Livewire prepends web unless it is explicitly present. Keep the configured upload throttle.
            $middleware = $config->get('livewire.temporary_file_upload.middleware') ?? 'throttle:60,1';
            $config->set('livewire.temporary_file_upload.middleware', [
                UsePanelSessionCookie::class, 'web', ...(array) $middleware,
            ]);
            Livewire::setUpdateRoute(static fn (array $handler, string $path): Route => Routes::post($path, $handler)
                ->middleware([UsePanelSessionCookie::class, 'web'])
                ->name('default-livewire.update'));
        });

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
            $this->app->make(PanelBrand::class),
        );
    }

    /**
     * Configures the unified Filament 5 FlexCMS `/admin` panel with both
     * `PackmanFilamentPlugin::enforce(true)` and `AzGuardPlugin::enforce(true)`.
     */
    public static function configurePanel(Panel $panel, PanelBrand $brand = new PanelBrand): Panel
    {
        $panel = $panel
            ->default()
            ->brandName($brand->name)
            ->authGuard(StaffUser::AUTH_GUARD)
            ->strictAuthorization()
            ->colors(ThemeplyOklchPalette::colors($brand->color))
            ->globalSearch(FlexGlobalSearchProvider::class)
            ->login()
            ->discoverClusters(
                in: dirname(__DIR__, 3).'/core/panels/src/Clusters',
                for: 'Flex\\Panels\\Clusters',
            )
            ->pages([
                FlexDashboard::class,
                SettingsOverviewPage::class,
            ])
            ->widgets([
                SiteOverviewWidget::class,
            ])
            ->middleware(class_exists(TrustHostsMiddleware::class) ? [TrustHostsMiddleware::class] : [], isPersistent: true)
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

        if (function_exists('app')) {
            if (app()->bound(NavigationRegistry::class)) {
                return app(NavigationRegistry::class)->filamentNavigationGroups($targetPanel);
            }

            if (app()->bound(PanelContributionRegistry::class)) {
                return app(PanelContributionRegistry::class)->navigation()->filamentNavigationGroups($targetPanel);
            }
        }

        return NavigationRegistry::withCoreGroups()->filamentNavigationGroups($targetPanel);
    }
}
