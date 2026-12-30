<?php

declare(strict_types=1);

namespace AzGuard;

use AzGuard\Laravel\Registrars\AzGuardConfigurationRegistrar;
use AzGuard\Laravel\Registrars\AzGuardExtensionRegistrar;
use AzGuard\Laravel\Registrars\AzGuardLaravelRegistrar;
use AzGuard\Laravel\Registrars\AzGuardRuntimeRegistrar;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Schema\AzGuardSchemaSets;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Api;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Schema\Enums\SchemaScope;

#[Api(since: '1.0')]
final class AzGuardServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        AzGuardConfigurationRegistrar::class,
        AzGuardRuntimeRegistrar::class,
        AzGuardStorageRegistrar::class,
        AzGuardExtensionRegistrar::class,
        AzGuardLaravelRegistrar::class,
    ];

    public function boot(): void
    {
        if ($this->app->make(PluginInspector::class)->facetsOf('axiomasoft.azguard') === null) {
            $this->app->make(PanelRegistry::class)->freeze(enabled: false);

            return;
        }

        $this->bootPackageRegistrars();

        if ($this->app->bound('config') && $this->app->make('config')->get('packman.schema.auto_load_migrations', true) === true) {
            foreach ($this->app->make(AzGuardSchemaSets::class)->sets() as $set) {
                if ($set->scope === SchemaScope::Central) {
                    $this->loadMigrationsFrom($set->path);
                }
            }
        }

        $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'azguard-migrations');
        $this->publishes([__DIR__.'/../config/azguard.php' => config_path('azguard.php')], 'azguard-config');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'azguard');
        $this->optimizes(optimize: 'azguard:catalog:cache', clear: 'azguard:catalog:clear', key: 'azguard');
    }
}
