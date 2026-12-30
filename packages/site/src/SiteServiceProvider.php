<?php

declare(strict_types=1);

namespace FlexCMS\Site;

use AzGuard\Scopes\Contracts\AssignmentScopeMembership;
use AzGuard\Scopes\ModelAssignmentScopeDefinition;
use FlexCMS\Identity\Contracts\AdminPanelPluginContributor;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Setup\Contracts\SiteDirectoryPort;
use FlexCMS\Site\Adapters\SetupSiteDirectoryAdapter;
use FlexCMS\Site\AzGuard\SiteAdminPanelPluginContributor;
use FlexCMS\Site\Capabilities\SiteCapabilities;
use FlexCMS\Site\Filament\SitePanelContribution;
use FlexCMS\Site\Http\ResolveSite;
use FlexCMS\Site\Http\TrustProxiesConfig;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Scopes\SiteMembership;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SiteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Relation::morphMap([
            'site' => Site::class,
        ]);

        $this->app->singleton(SiteCapabilities::class);
        $this->app->singleton(SiteMembership::class);
        $this->app->bind(AssignmentScopeMembership::class, SiteMembership::class);
        $this->app->singleton(
            ModelAssignmentScopeDefinition::class,
            static fn (): ModelAssignmentScopeDefinition => ModelAssignmentScopeDefinition::make(Site::class, type: 'site'),
        );
        $this->app->singleton(
            ResolveSite::class,
            static fn (Application $app): ResolveSite => new ResolveSite($app->make(DatabaseManager::class)),
        );
        $this->app->singleton(
            TrustProxiesConfig::class,
            static fn (Application $app): TrustProxiesConfig => new TrustProxiesConfig($app->make(ConfigRepository::class)),
        );
        $this->app->singleton(SiteAdminPanelPluginContributor::class);
        $this->app->tag([SiteAdminPanelPluginContributor::class], AdminPanelPluginContributor::class);
        $this->app->singleton(SiteDirectoryPort::class, SetupSiteDirectoryAdapter::class);

        $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
            $registry->register(SitePanelContribution::contribution());
        });

        SchemaExtensions::registerProviders($this->app, SiteSchemaSets::class);
    }
}
