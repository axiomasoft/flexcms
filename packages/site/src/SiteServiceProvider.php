<?php

declare(strict_types=1);

namespace Flex\Site;

use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Scopes\Contracts\AssignmentScopeMembership;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\WorkScopeDirectory;
use Flex\Identity\Contracts\AdminPanelPluginContributor;
use Flex\Identity\Data\AdminTenant;
use Flex\Panels\Laravel\PanelContributions;
use Flex\Setup\Contracts\SiteDirectoryPort;
use Flex\Site\Adapters\EloquentSiteDirectory;
use Flex\Site\Adapters\SetupSiteDirectoryAdapter;
use Flex\Site\AzGuard\SiteAdminPanelPluginContributor;
use Flex\Site\Capabilities\SiteCapabilities;
use Flex\Site\Contracts\SiteDirectory;
use Flex\Site\Http\ResolveSite;
use Flex\Site\Http\TrustConfiguredProxies;
use Flex\Site\Http\TrustProxiesConfig;
use Flex\Site\Models\Site;
use Flex\Site\Scopes\SiteAssignmentScope;
use Flex\Site\Scopes\SiteMembership;
use Flex\Site\Scopes\SiteWorkScopeDirectory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SiteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Relation::morphMap([
            SiteAssignmentScope::TYPE => Site::class,
        ]);

        $this->app->scoped(SiteCapabilities::class);
        $this->app->singleton(SiteMembership::class);
        $this->app->bind(AssignmentScopeMembership::class, SiteMembership::class);
        $this->app->singleton(
            SiteAssignmentScope::class,
            static fn (Application $app): SiteAssignmentScope => new SiteAssignmentScope(
                $app->bound(AdminTenant::class),
                $app->make(ConfiguredInstallation::class)->installationId,
            ),
        );
        $this->app->tag([SiteAssignmentScope::class], AssignmentScopeDefinition::class);
        $this->app->singleton(
            ResolveSite::class,
            static fn (Application $app): ResolveSite => new ResolveSite($app->make(DatabaseManager::class)),
        );
        Configuration::bind($this->app, 'trustedproxy', TrustProxiesConfig::class, TrustProxiesConfig::fromArray(...));
        $this->app->bind(TrustProxies::class, TrustConfiguredProxies::class);
        $this->app->singleton(SiteAdminPanelPluginContributor::class);
        $this->app->tag([SiteAdminPanelPluginContributor::class], AdminPanelPluginContributor::class);
        $this->app->singleton(SiteDirectory::class, EloquentSiteDirectory::class);
        $this->app->singleton(SiteDirectoryPort::class, SetupSiteDirectoryAdapter::class);
        $this->app->scoped(WorkScopeDirectory::class, SiteWorkScopeDirectory::class);

        PanelContributions::register($this->app, SiteModule::class);

        SchemaExtensions::registerProviders($this->app, SiteSchemaSets::class);
    }
}
