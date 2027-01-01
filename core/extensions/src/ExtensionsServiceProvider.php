<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Enums\ActivationProfile;
use Flex\Extensions\Internal\ExtensionRecovery;
use Flex\Extensions\Packman\ActivationWorker;
use Flex\Extensions\Packman\DeclarativeBlockModule;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Modules\Discovery\ModuleInventory;
use Flex\Foundation\Recovery\Contracts\RestoreEpochListener;
use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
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
            profile: $app->make(ActivationProfile::class),
        ));
        $this->app->singleton(ExtensionRecovery::class);
        $this->app->tag(ExtensionRecovery::class, [RestrictionOwner::class, RestoreEpochListener::class]);
        $this->app->bindIf(DisablePackageAction::class, DisablePackage::class);
        $this->app->singletonIf(ActivationProfile::class, static fn (): ActivationProfile => ActivationProfile::Disabled);
        $this->app->singleton(ActivationWorker::class);
        $this->app->bind(HandlerPolicy::class, static fn (Application $app): HandlerPolicy => new HandlerPolicy(
            $app->make(TenantContextResolver::class),
            $app->make(ActivationProfile::class),
            $app->make(ActivationWorker::class),
            $app->runningInConsole(),
        ));
        $this->app->tag(DeclarativeBlockModule::class, ModuleInventory::BUNDLED);
        $this->app->tag(HandlerPolicy::class, ModuleActivationGate::class);

        PanelContributions::register($this->app, ExtensionsModule::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->app->make(Gate::class)->define('flex.lifecycle.enable', [HandlerPolicy::class, 'enable']);
            $this->app->make(Gate::class)->define('flex.lifecycle.inspect', [HandlerPolicy::class, 'inspect']);
            $this->commands([Console\RunRequests::class]);
        }
    }
}
