<?php

declare(strict_types=1);

namespace Flex\Site;

use AzGuard\Scopes\Contracts\AssignmentScopeMembership;
use AzGuard\Scopes\ModelAssignmentScopeDefinition;
use Flex\Identity\Contracts\AdminPanelPluginContributor;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Panels\Registry\PanelContributionRegistry;
use Flex\Setup\Contracts\SiteDirectoryPort;
use Flex\Site\Adapters\SetupSiteDirectoryAdapter;
use Flex\Site\AzGuard\SiteAdminPanelPluginContributor;
use Flex\Site\Capabilities\SiteCapabilities;
use Flex\Site\Filament\SitePanelContribution;
use Flex\Site\Http\ResolveSite;
use Flex\Site\Http\TrustProxiesConfig;
use Flex\Site\Models\Site;
use Flex\Site\Scopes\SiteMembership;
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

        $this->app->scoped(SiteCapabilities::class);
        $this->app->afterResolving(SiteCapabilities::class, static function (SiteCapabilities $capabilities, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($capabilities);
            }
        });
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
