<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\Contracts\ExtensionGrantRepository;
use FlexCMS\Extensions\Filament\ExtensionsPanelContribution;
use FlexCMS\Extensions\Internal\CompositeModuleDiscovery;
use FlexCMS\Extensions\Internal\StoredExtensionGrantRepository;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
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
        $this->app->bind(ExtensionGrantRepository::class, StoredExtensionGrantRepository::class);
        $this->app->bind('flexcms.recovery.extension_grants', StoredExtensionGrantRepository::class);
        $this->app->bindIf(DisablePackageAction::class, DisablePackage::class);
        $this->app->extend(ModuleDiscovery::class, static fn (ModuleDiscovery $modules): ModuleDiscovery => new CompositeModuleDiscovery($modules));
        $this->app->tag(HandlerPolicy::class, ModuleActivationGate::class);

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(ExtensionsPanelContribution::contribution());
            });
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'extensions');
        if ($this->app->runningInConsole()) {
            $this->app->make(Gate::class)->define('corex.lifecycle.enable', [HandlerPolicy::class, 'enable']);
            $this->app->make(Gate::class)->define('corex.lifecycle.inspect', [HandlerPolicy::class, 'inspect']);
            $this->commands([Console\RunRequests::class]);
        }
    }
}
