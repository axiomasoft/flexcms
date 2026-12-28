<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Bridge\Admin\RequireSite;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\SiteOverviewWidget;
use AzGuard\Contracts\Panels\PanelRegistry as AzGuardPanelRegistry;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\FilamentDefinitions;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Packman\Filament\PackmanFilamentPlugin;

final class AdminPanelProvider extends PanelProvider
{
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
     * Configures the modular FlexCMS Filament 5 admin panel.
     *
     * Plugin authorization wiring:
     * - `PackmanFilamentPlugin::make()->guardPanel('admin')->enforce()` is always active
     *   and backed by `CmsFilamentSurfaceGate` (`SiteAccessGuard` fail-closed).
     * - `AzGuardPlugin::make()->guardPanel('admin')` is attached when AzGuard's
     *   `PanelRegistry` is frozen with an `'admin'` panel registered. Both plugins share
     *   `guardPanel('admin')` so they never conflict (`AzGuardPlugin` uses
     *   `FilamentDefinitions::Enums` and `enforce(false)` because FlexCMS's `SiteUser` is
     *   a readonly principal authorized via `CoreX\Access` / `SiteAccessGuard`).
     * - All module plugins (Content, Publication, Media, Sites, Forms, Extensions,
     *   optional Storefront, optional Chat) are resolved from `AdminPanelPluginRegistry`.
     */
    public static function configurePanel(Panel $panel): Panel
    {
        $brandName = 'FlexCMS';
        if (function_exists('config') && app()->bound('config')) {
            $configured = config('flexcms.brand_name', 'FlexCMS');
            if (is_string($configured) && $configured !== '') {
                $brandName = $configured;
            }
        }

        $panel = $panel
            ->default()
            ->brandName($brandName)
            ->login()
            ->navigationGroups(self::navigationGroups())
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                SiteOverviewWidget::class,
            ])
            ->middleware([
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
                RequireSite::class,
            ])
            ->plugin(PackmanFilamentPlugin::make()->guardPanel('admin')->enforce());

        if (self::shouldAttachAzGuardPlugin()) {
            $panel->plugin(
                AzGuardPlugin::make()
                    ->guardPanel('admin')
                    ->definitions(FilamentDefinitions::Enums)
                    ->enforce(false)
                    ->navigationGroup(self::translate('admin.nav.access', 'Access'))
                    ->resources(
                        roles: false,
                        roleGrants: false,
                        permissionGrants: false,
                        permissions: false,
                        panels: false,
                        doctor: false,
                    ),
            );
        }

        if (app()->bound(AdminPanelPluginRegistry::class)) {
            $plugins = app(AdminPanelPluginRegistry::class)->forPanel('admin');
            if ($plugins !== []) {
                $panel->plugins($plugins);
            }
        }

        return $panel;
    }

    /** @return list<NavigationGroup> */
    public static function navigationGroups(): array
    {
        return [
            NavigationGroup::make()->label(self::translate('admin.nav.content', 'Content')),
            NavigationGroup::make()->label(self::translate('admin.nav.site', 'Site')),
            NavigationGroup::make()->label(self::translate('admin.nav.commerce', 'Commerce')),
            NavigationGroup::make()->label(self::translate('admin.nav.communication', 'Communication')),
            NavigationGroup::make()->label(self::translate('admin.nav.extensions', 'Extensions')),
            NavigationGroup::make()->label(self::translate('admin.nav.access', 'Access')),
        ];
    }

    public static function shouldAttachAzGuardPlugin(): bool
    {
        if (! class_exists(AzGuardPlugin::class) || ! interface_exists(AzGuardPanelRegistry::class)) {
            return false;
        }

        if (! app()->bound(AzGuardPanelRegistry::class)) {
            return false;
        }

        $registry = app(AzGuardPanelRegistry::class);

        return $registry->isFrozen() && $registry->find('admin') !== null;
    }

    private static function translate(string $key, string $fallback): string
    {
        if (! app()->bound('translator')) {
            return $fallback;
        }

        $value = __($key);

        return is_string($value) && $value !== $key ? $value : $fallback;
    }
}
