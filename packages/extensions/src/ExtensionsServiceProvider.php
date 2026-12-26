<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Extensions\Contracts\{DisablePackageAction, ExtensionGrantRepository};
use FlexCMS\Extensions\Filament\ExtensionsFilamentPlugin;
use FlexCMS\Extensions\Internal\StoredExtensionGrantRepository;
use FlexCMS\Extensions\Packman\DeclarativeBlockModule;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\ServiceProvider;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Schema\Laravel\SchemaExtensions;

final class ExtensionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
        if (class_exists(AdminPanelPluginRegistry::class)) {
            $this->app->afterResolving(AdminPanelPluginRegistry::class, static function (AdminPanelPluginRegistry $registry): void {
                $registry->register('admin', ExtensionsFilamentPlugin::make());
            });
        }
        $this->app->bind(ExtensionGrantRepository::class, StoredExtensionGrantRepository::class);
        $this->app->bind('flexcms.recovery.extension_grants', StoredExtensionGrantRepository::class);
        $this->app->bindIf(DisablePackageAction::class, DisablePackage::class);
        $this->app->extend(ModuleDiscovery::class, static fn (ModuleDiscovery $modules) => new class($modules) implements ModuleDiscovery {
            public function __construct(private ModuleDiscovery $modules) {}

            public function discover(): array
            {
                return [...$this->modules->discover(), (new DeclarativeBlockModule)->manifest()];
            }
        });
        $this->app->tag(HandlerPolicy::class, ModuleActivationGate::class);
        if (class_exists(\FlexCMS\Sites\Capabilities\SiteCapabilities::class)) {
            $this->app->afterResolving(\FlexCMS\Sites\Capabilities\SiteCapabilities::class, static function (\FlexCMS\Sites\Capabilities\SiteCapabilities $capabilities): void {
                $capabilities->enable('extensions');
            });
        }
        if (interface_exists(\FlexCMS\Sites\Contracts\ModulePermissionContributor::class)) {
            $this->app->singleton('extensions.permission_contributor', static fn (): \FlexCMS\Sites\Contracts\ModulePermissionContributor => new class implements \FlexCMS\Sites\Contracts\ModulePermissionContributor {
                public function modulePermissions(): array
                {
                    return ['install', 'disable'];
                }
            });
            $this->app->tag('extensions.permission_contributor', \FlexCMS\Sites\Contracts\ModulePermissionContributor::class);
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/Filament', 'extensions');
        if ($this->app->runningInConsole() && !getenv('SITES_INSTALLER_ID')) {
            $this->app->make(Gate::class)->define('corex.lifecycle.enable', [HandlerPolicy::class, 'enable']);
            $this->app->make(Gate::class)->define('corex.lifecycle.inspect', [HandlerPolicy::class, 'inspect']);
            $this->commands([Console\RunRequests::class]);
        }
    }
}
