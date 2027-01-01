<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

use AzGuard\Audit\AuditPlugin;
use AzGuard\Filament\FilamentTenantResolver;
use AzGuard\Filament\Sources\FilamentSource;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Panels\TransactionReads;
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
                // Commands hold a lock against revocation. Read-only queries see grants and data
                // in the same PostgreSQL snapshot after the runtime role has been selected.
                DatabaseSource::make()->withSharedTransactionReads(TransactionReads::LockedOrSnapshot),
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
