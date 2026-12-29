<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Config\Data\CoreOptions;
use CoreX\Context\Contracts\ControlStoreIsolation;
use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use FlexCMS\Sites\Admin\CmsFilamentSurfaceGate;
use FlexCMS\Sites\Admin\SitesFilamentPlugin;
use FlexCMS\Sites\Context\BoxedTenantContext;
use FlexCMS\Sites\Context\GuestWorkScope;
use FlexCMS\Sites\Context\IndependentControlStore;
use FlexCMS\Sites\Context\InstallationMarker;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Context\SitePrincipalAuthority;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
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
        $this->app->singleton(SiteSettingsRepository::class);
        $this->app->bind(SiteManager::class, static fn (Application $app): SiteManager => new SiteManager(
            resolver: $app->make(ResolveSite::class),
            directory: $app->make(Contracts\SiteDirectory::class),
            settings: $app->make(SiteSettingsRepository::class),
        ));
        if ($this->app->resolved(CoreOptions::class)) {
            throw new \LogicException('sites.early_options');
        }
        $deployment = getenv('SITES_DEPLOYMENT');
        $config = $this->app->make(ConfigRepository::class);
        $config->set([
            'corex.tenant_context.resolver' => BoxedTenantContext::class,
            'corex.scope.deployment_id' => ($deployment !== false && $deployment !== '') ? $deployment : null,
            'corex.scope.control_connection' => 'control',
            'corex.scope.central_jobs' => [Queue\SiteJobPayload::class],
        ]);

        $config->set('auth.providers.users', ['driver' => 'sites']);
        $this->app->make(AuthManager::class)->provider('sites', static fn (Application $app): Auth\SiteUserProvider => $app->make(Auth\SiteUserProvider::class));
        SchemaExtensions::registerProviders($this->app, SitesModule::class);
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->app->make('view')->addNamespace('sites-admin', __DIR__.'/../resources/views');
        }
        $installer = getenv('SITES_INSTALLER_ID');
        if (! $this->app->runningInConsole() || $installer === false || $installer === '') {
            return;
        }
        $this->app->tag(Installation\SitesActivation::class, ModuleActivationGate::class);
        $this->app->make(Gate::class)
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
        $this->app->extend(ModuleDiscovery::class, static fn (ModuleDiscovery $packages): ModuleDiscovery => new class($packages) implements ModuleDiscovery
        {
            public function __construct(private ModuleDiscovery $packages) {}

            public function discover(): array
            {
                return [...$this->packages->discover(), (new SitesModule)->manifest()];
            }
        });
    }
}
