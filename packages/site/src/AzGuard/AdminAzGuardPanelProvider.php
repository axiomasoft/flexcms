<?php

declare(strict_types=1);

namespace FlexCMS\Site\AzGuard;

use AzGuard\Audit\AuditPlugin;
use AzGuard\Filament\FilamentTenantResolver;
use AzGuard\Filament\Sources\FilamentSource;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Scopes\ModelAssignmentScopeDefinition;
use AzGuard\Scopes\ScopesPlugin;
use AzGuard\Sources\Database\DatabaseSource;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Models\StaffUser;
use FlexCMS\Site\Scopes\SiteMembership;

final class AdminAzGuardPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'admin';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Admin')
            ->default()
            ->for(StaffUser::class, guard: StaffUser::AUTH_GUARD)
            ->permissions([
                DatabaseSource::make(),
                FilamentSource::make('admin'),
            ])
            ->tenantResolvers([
                FilamentTenantResolver::class,
            ])
            ->plugins([
                ScopesPlugin::required(
                    ModelAssignmentScopeDefinition::make(Site::class, type: 'site'),
                )->requireMembership(SiteMembership::class),
                AuditPlugin::make(),
            ]);
    }
}
