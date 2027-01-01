<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Contracts\ExtensionGrantRepository;
use Flex\Extensions\Filament\ExtensionsPanelContribution;
use Flex\Extensions\Internal\CompositeModuleDiscovery;
use Flex\Extensions\Internal\StoredExtensionGrantRepository;
use Flex\Extensions\Packman\EnsureHandler;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Panels\Registries\PanelContributionRegistry;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Schema\Laravel\SchemaExtensions;

final class ExtensionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/flex-extensions.php', 'flex-extensions');
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
        $this->app->singleton(PackageStoreOptions::class, static function (Application $app): PackageStoreOptions {
            $raw = $app->make(Repository::class)->get('flex-extensions', []);
            /** @var array<string, mixed> $config */
            $config = is_array($raw) ? $raw : [];

            return PackageStoreOptions::fromConfig($config, $app->basePath('bootstrap/trust.json'));
        });
        $this->app->singleton(PackageStore::class, static fn (Application $app): PackageStore => new PackageStore(
            options: $app->make(PackageStoreOptions::class),
            appBasePath: $app->basePath(),
        ));
        $this->app->bind(ExtensionGrantRepository::class, StoredExtensionGrantRepository::class);
        $this->app->bind('flexcms.recovery.extension_grants', StoredExtensionGrantRepository::class);
        $this->app->bindIf(DisablePackageAction::class, DisablePackage::class);
        $this->app->singleton(EnsureHandler::class);
        $this->app->bind(ApplyPackage::class, static fn (Application $app): ApplyPackage => new ApplyPackage(
            leases: $app->make(ClaimRequest::class),
            store: $app->make(PackageStore::class),
            handler: $app->make(EnsureHandler::class),
        ));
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
