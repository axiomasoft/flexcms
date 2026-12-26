<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Config\Data\CoreOptions;
use CoreX\Context\Contracts\{ControlStoreIsolation, PhysicalBindingVerifier, WorkPrincipalAuthority};
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Admin\{AdminPanelPluginRegistry, CmsFilamentSurfaceGate, SitesFilamentPlugin};
use FlexCMS\Sites\Context\{BoxedTenantContext, GuestWorkScope, IndependentControlStore, InstallationMarker, SiteDataContext, SitePrincipalAuthority};
use Illuminate\Support\ServiceProvider;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Schema\Laravel\SchemaExtensions;

final class SitesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Capabilities\SiteCapabilities::class);
        $this->app->singleton(SiteAccessGuard::class);
        $this->app->singletonIf(AdminPanelPluginRegistry::class);
        $this->app->afterResolving(AdminPanelPluginRegistry::class, static function (AdminPanelPluginRegistry $registry): void {
            $registry->register('admin', SitesFilamentPlugin::make());
        });
        if (interface_exists(FilamentSurfaceGate::class)) {
            $this->app->scoped(FilamentSurfaceGate::class, CmsFilamentSurfaceGate::class);
        }
        $this->app->scoped(SiteDataContext::class);
        $this->app->scoped(GuestWorkScope::class);
        $this->app->bind(Contracts\SiteDirectory::class, Internal\StoredSiteDirectory::class);
        $this->app->bind(Contracts\PageConsumers::class, Internal\StoredPageConsumers::class);
        if ($this->app->resolved(CoreOptions::class)) {
            throw new \LogicException('sites.early_options');
        }
        $this->app['config']->set([
            'corex.tenant_context.resolver' => BoxedTenantContext::class,
            'corex.scope.deployment_id' => getenv('SITES_DEPLOYMENT') ?: null,
            'corex.scope.control_connection' => 'control',
            'corex.scope.central_jobs' => [Queue\SiteJobPayload::class],
        ]);

        $this->app['config']->set('auth.providers.users', ['driver' => 'sites']);
        $this->app['auth']->provider('sites', fn ($app) => $app->make(Auth\SiteUserProvider::class));
        SchemaExtensions::registerProviders($this->app, SitesModule::class);
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->app['view']->addNamespace('sites-admin', dirname(__DIR__).'/resources/views');
        }
        if (!$this->app->runningInConsole() || !getenv('SITES_INSTALLER_ID')) {
            return;
        }
        $this->app->tag(Installation\SitesActivation::class, \Packman\Modules\Contracts\Lifecycle\ModuleActivationGate::class);
        $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class)
            ->define('corex.lifecycle.enable', [Installation\SitesActivation::class, 'enable']);
    }

    /** CoreX registers its defaults during register(). Override only in this application. */
    public function bindContext(): void
    {
        foreach ([
            WorkPrincipalAuthority::class => SitePrincipalAuthority::class,
            PhysicalBindingVerifier::class => InstallationMarker::class,
            ControlStoreIsolation::class => IndependentControlStore::class,
        ] as $contract => $class) {
            if ($this->app->resolved($contract) || $this->app->resolved(CoreOptions::class)) {
                throw new \LogicException('sites.early_context');
            }
            $this->app->scoped($contract, $class);
        }
        $this->app->extend(ModuleDiscovery::class, static fn (ModuleDiscovery $packages) => new class($packages) implements ModuleDiscovery {
            public function __construct(private ModuleDiscovery $packages) {}

            public function discover(): array
            {
                return [...$this->packages->discover(), (new SitesModule)->manifest()];
            }
        });
    }
}
