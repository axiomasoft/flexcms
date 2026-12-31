<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

use AzGuard\Audit\AuditPlugin;
use AzGuard\Filament\FilamentTenantResolver;
use AzGuard\Filament\Sources\FilamentSource;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Sources\Database\DatabaseSource;
use Flex\Identity\Contracts\AdminPanelPluginContributor;
use Flex\Identity\Models\StaffUser;

final class AdminAzGuardPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'admin';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        $plugins = [];
        foreach ($this->app->tagged(AdminPanelPluginContributor::class) as $contributor) {
            if ($contributor instanceof AdminPanelPluginContributor) {
                array_push($plugins, ...$contributor->plugins());
            }
        }
        $plugins[] = AuditPlugin::make();

        return $panel
            ->label('Admin')
            ->default()
            ->for(StaffUser::class, guard: StaffUser::AUTH_GUARD)
            ->roles([
                OwnerRole::class,
            ])
            ->permissions([
                DatabaseSource::make(),
                FilamentSource::make('admin'),
            ])
            ->tenantResolvers([
                FilamentTenantResolver::class,
            ])
            ->scopeResolvers([
                ExecutionContextScopeResolver::class,
            ])
            ->plugins($plugins);
    }
}
