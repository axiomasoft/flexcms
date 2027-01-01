<?php

declare(strict_types=1);

namespace Flex\Panels;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Settings\SettingsSchemaRegistry as FoundationSettingsSchemaRegistry;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Panels\Contracts\SavedViewInventory;
use Flex\Panels\Data\PanelSession;
use Flex\Panels\Http\Middleware\EnterPackmanPanel;
use Flex\Panels\Laravel\BoxedSavedViewInventory;
use Flex\Panels\Laravel\FencedSavedViewRepository;
use Flex\Panels\Laravel\SavedViewModuleReferences;
use Flex\Panels\Registries\AppPlacementRegistry;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Registries\SearchProviderRegistry;
use Flex\Panels\Registries\SettingsFormRegistry;
use Flex\Panels\Registries\SlotRegistry;
use Flex\Panels\Security\FeatureGatedFilamentSurfaceGate;
use Flex\Panels\Support\ThemeColorSanitizer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Panels\Laravel\PanelsServiceProvider as PackmanPanelsServiceProvider;
use Packman\Panels\SavedViews\Contracts\SavedViewRepository;
use Psr\Log\LoggerInterface;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PanelsServiceProvider extends ServiceProvider
{
    /** @var array<string,true> Canonical bindings with an extender on the factory. */
    private array $extendedFactories = [];

    private bool $attaching = false;

    #[Override]
    public function register(): void
    {
        Configuration::bind($this->app, 'session', PanelSession::class, PanelSession::fromArray(...));

        if ($this->app->bound('config')) {
            $config = $this->app->make('config');
            $compiled = $config->get('view.compiled');
            if (! is_string($compiled) || $compiled === '' || ! is_dir($compiled)) {
                $config->set('view.compiled', sys_get_temp_dir());
            }
        }

        $this->app->singleton(NavigationRegistry::class, static fn (): NavigationRegistry => NavigationRegistry::withCoreGroups());
        $this->app->singleton(SlotRegistry::class, static fn (Container $app): SlotRegistry => new SlotRegistry(
            logger: $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null,
        ));
        $this->app->singleton(SettingsFormRegistry::class, static fn (Container $app): SettingsFormRegistry => new SettingsFormRegistry(
            foundation: $app->bound(FoundationSettingsSchemaRegistry::class)
                ? $app->make(FoundationSettingsSchemaRegistry::class)
                : null,
        ));
        $this->app->singleton(SearchProviderRegistry::class);
        $this->app->singleton(AppPlacementRegistry::class);
        $this->app->singleton(PanelContributionRegistry::class, static function (Container $app): PanelContributionRegistry {
            $registry = new PanelContributionRegistry(
                navigation: $app->make(NavigationRegistry::class),
                slots: $app->make(SlotRegistry::class),
                settingsSchemas: $app->make(SettingsFormRegistry::class),
                placements: $app->make(AppPlacementRegistry::class),
            );

            if ($app->bound(CompiledRegistryStore::class)) {
                $store = $app->make(CompiledRegistryStore::class);
                if ($store->exists()) {
                    $registry->loadFromCompiledModules($store->load());
                }
            }

            return $registry;
        });
        $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry, Container $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($registry);
            }
        });

        if (interface_exists(FilamentSurfaceGate::class)) {
            $this->app->extend(
                FilamentSurfaceGate::class,
                static fn (FilamentSurfaceGate $gate, Container $app): FilamentSurfaceGate => $gate instanceof FeatureGatedFilamentSurfaceGate
                    ? $gate
                    : new FeatureGatedFilamentSurfaceGate($gate, $app->make(PanelContributionRegistry::class)),
            );
        }

        $this->app->register(PackmanPanelsServiceProvider::class);
        $this->app->singletonIf(SavedViewInventory::class, BoxedSavedViewInventory::class);
        $this->app->tag(SavedViewModuleReferences::class, ModuleReferences::class);

        if ($this->app instanceof Application) {
            $binding = $this->app->getAlias(SavedViewRepository::class);

            if (! $this->app->isShared($binding) || ! $this->app->resolved($binding)) {
                $this->extendedFactories[$binding] = true;
            }
            $this->app->beforeResolving(function (string $binding, array $_, Application $app): void {
                $this->prepareRepository($binding, $app);
            });
        }

        $this->app->extend(SavedViewRepository::class, $this->decorate(...));
    }

    public function boot(): void
    {
        if (! Str::hasMacro('sanitizeCssColor')) {
            Str::macro(
                'sanitizeCssColor',
                fn (?string $color): ?string => $color === null ? null : ThemeColorSanitizer::sanitize($color),
            );
        }

        if ($this->app->bound('view')) {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'flex-panels');
        }

        if ($this->app->bound('router')) {
            $router = $this->app->make(Router::class);
            if (! array_key_exists(EnterPackmanPanel::ALIAS, $router->getMiddleware())) {
                $router->aliasMiddleware(EnterPackmanPanel::ALIAS, EnterPackmanPanel::class);
            }
        }
    }

    private function prepareRepository(string $binding, Application $app): void
    {
        if ($this->attaching || $binding !== $app->getAlias(SavedViewRepository::class)) {
            return;
        }

        if (! $app->isShared($binding) || ! $app->resolved($binding)) {
            if (! isset($this->extendedFactories[$binding])) {
                $this->extendedFactories[$binding] = true;
                $app->extend($binding, $this->decorate(...));
            }

            return;
        }

        // A warm extend changes only the occupied cache slot. Resolve the current
        // host lazily, keeping that slot occupied during native refresh callbacks.
        $this->attaching = true;

        try {
            if (! $app->make($binding) instanceof FencedSavedViewRepository) {
                $app->extend($binding, $this->decorate(...));
            }
        } finally {
            $this->attaching = false;
        }
    }

    private function decorate(SavedViewRepository $host): FencedSavedViewRepository
    {
        return $host instanceof FencedSavedViewRepository ? $host : new FencedSavedViewRepository(inner: $host, app: $this->app);
    }
}
