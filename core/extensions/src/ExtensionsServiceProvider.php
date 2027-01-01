<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Internal\ExtensionRecovery;
use Flex\Foundation\Recovery\Contracts\RestoreEpochListener;
use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
use Flex\Extensions\Packman\DeclarativeBlockModule;
use Flex\Extensions\Packman\EnsureHandler;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Modules\Discovery\ModuleInventory;
use Flex\Panels\Laravel\PanelContributions;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Schema\Laravel\SchemaExtensions;

final class ExtensionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/flex-extensions.php', 'flex-extensions');
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
        Configuration::bind($this->app, 'flex-extensions', PackageStoreOptions::class,
            fn (array $config): PackageStoreOptions => PackageStoreOptions::fromConfig($config, $this->app->basePath('bootstrap/trust.json')));
        $this->app->singleton(PackageStore::class, static fn (Application $app): PackageStore => new PackageStore(
            options: $app->make(PackageStoreOptions::class),
            appBasePath: $app->basePath(),
        ));
        $this->app->singleton(ExtensionRecovery::class);
        $this->app->tag(ExtensionRecovery::class, [RestrictionOwner::class, RestoreEpochListener::class]);
        $this->app->bindIf(DisablePackageAction::class, DisablePackage::class);
        $this->app->singleton(EnsureHandler::class);
        $this->app->bind(ApplyPackage::class, static fn (Application $app): ApplyPackage => new ApplyPackage(
            leases: $app->make(ClaimRequest::class),
            store: $app->make(PackageStore::class),
            handler: $app->make(EnsureHandler::class),
        ));
        $this->app->tag(DeclarativeBlockModule::class, ModuleInventory::BUNDLED);
        $this->app->tag(HandlerPolicy::class, ModuleActivationGate::class);

        PanelContributions::register($this->app, ExtensionsModule::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'extensions');
        if ($this->app->runningInConsole()) {
            $this->app->make(Gate::class)->define('flex.lifecycle.enable', [HandlerPolicy::class, 'enable']);
            $this->app->make(Gate::class)->define('flex.lifecycle.inspect', [HandlerPolicy::class, 'inspect']);
            $this->commands([Console\RunRequests::class]);
        }
    }
}
