<?php

declare(strict_types=1);

namespace Packman\Plugins\Laravel;

use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as FoundationApplication;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Contributions\Capabilities;
use Packman\Plugins\Contracts\Contributions\Contributions;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginActivationGate;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Internal\Capabilities\CapabilitiesRegistry;
use Packman\Plugins\Internal\Contributions\ExtensionRegistry;
use Packman\Plugins\Internal\Contributions\FrozenContributions;
use Packman\Plugins\Internal\Graph\PluginCatalog;
use Packman\Plugins\Internal\Wiring\PluginFacetCoordinator;
use Packman\Plugins\Laravel\Console\ExtensionsCommand;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ExtensionRegistrar implements PackageRegistrar
{
    /** @param class-string<ExtensionPlugin> ...$plugins */
    public static function builtIn(string ...$plugins): void
    {
        self::builtInFor(Container::getInstance(), ...$plugins);
    }

    /** @param class-string<ExtensionPlugin> ...$plugins */
    public static function builtInFor(ContainerContract $container, string ...$plugins): void
    {
        $catalog = self::catalog($container);

        foreach ($plugins as $plugin) {
            $catalog->builtIn($plugin);
        }
    }

    /** @param class-string<PluginActivationGate> $gate */
    public static function addActivationGate(ContainerContract $container, string $gate): void
    {
        self::catalog($container)->addActivationGate($gate);
    }

    /** @param class-string<PluginActivationGate>|null $except Optional local gate replaced by an explicit preview configuration. */
    public static function activationGateFor(ContainerContract $container, ?string $except = null): ?PluginActivationGate
    {
        return self::catalog($container)->activationGate($container, $except);
    }

    public static function hasPendingPlugins(Application $app): bool
    {
        if (
            $app->resolved(FrozenContributions::class)
            || $app->resolved(PluginInspector::class)
            || ! $app->bound(FrozenContributions::class)
        ) {
            return true;
        }

        if ($app instanceof FoundationApplication && array_key_exists(PluginInspector::class, $app->getBindings())) {
            return true;
        }

        if ($app->bound(PluginCatalog::class) && $app->make(PluginCatalog::class)->hasBuiltIn()) {
            return true;
        }

        $tagged = $app->tagged(ExtensionPlugin::class);

        if (is_countable($tagged) && count($tagged) > 0) {
            return true;
        }

        if ($app->bound(Repository::class)) {
            $configured = $app->make(Repository::class)->get('packman.plugins', []);

            if (is_array($configured) && $configured !== []) {
                return true;
            }
        }

        return false;
    }

    public function register(Application $app): void
    {
        $app->singletonIf(PluginCatalog::class, static fn (): PluginCatalog => new PluginCatalog);
        $app->singletonIf(PluginFacetCoordinator::class, static fn (): PluginFacetCoordinator => new PluginFacetCoordinator);

        $app->singletonIf(FrozenContributions::class, static function (Application $app): FrozenContributions {
            [$configured, $disabled] = self::coordinator($app)->pluginConfiguration($app);
            $catalog = $app->make(PluginCatalog::class);

            return $catalog->compile($app, $configured, $disabled);
        });

        if (! $app->bound(Contributions::class)) {
            $app->alias(FrozenContributions::class, Contributions::class);
        }

        if (! $app->bound(PluginInspector::class)) {
            $app->alias(FrozenContributions::class, PluginInspector::class);
        }

        $app->beforeResolving(OptionsFactory::class, static function (string $abstract, array $parameters, mixed $container): void {
            if (! $container instanceof Application || $container->bound($abstract)) {
                return;
            }

            self::coordinator($container)->registerPluginOptions($container, self::catalog($container), $abstract);
        });

        $app->afterResolving(FrozenContributions::class, static function (FrozenContributions $contributions, Application $app): void {
            self::coordinator($app)->wirePluginFacets($app, $contributions);
        });

        self::coordinator($app)->registerSchemaResolutionHooks($app, self::hasPendingPlugins(...));

        $app->singletonIf(Capabilities::class, static fn (Application $app): Capabilities => new CapabilitiesRegistry(
            $app->make(FrozenContributions::class),
            $app,
        ));

        $app->singletonIf(ExtensionRegistry::class, static fn (Application $app): ExtensionRegistry => new ExtensionRegistry(
            $app->make(FrozenContributions::class),
            $app,
        ));

        if (! $app->bound(Extensions::class)) {
            $app->alias(ExtensionRegistry::class, Extensions::class);
        }
    }

    public function boot(Application $app): void
    {
        $catalog = self::catalog($app);
        $catalog->assertNoLateTaggedRegistrations($app);
        self::coordinator($app)->registerPluginOptions($app, $catalog);

        if ($app->runningInConsole()) {
            $app->make(Dispatcher::class)->listen(ArtisanStarting::class, self::registerCommands(...));
        }
    }

    private static function catalog(ContainerContract $container): PluginCatalog
    {
        $container->singletonIf(PluginCatalog::class, static fn (): PluginCatalog => new PluginCatalog);

        return $container->make(PluginCatalog::class);
    }

    private static function coordinator(Application $app): PluginFacetCoordinator
    {
        $app->singletonIf(PluginFacetCoordinator::class, static fn (): PluginFacetCoordinator => new PluginFacetCoordinator);

        return $app->make(PluginFacetCoordinator::class);
    }

    private static function registerCommands(ArtisanStarting $event): void
    {
        $event->artisan->resolveCommands([ExtensionsCommand::class]);
    }
}
