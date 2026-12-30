<?php

declare(strict_types=1);

namespace FlexCMS\Panels;

use FlexCMS\Foundation\Foundation\Contracts\ModuleReferences;
use FlexCMS\Foundation\Settings\SettingsSchemaRegistry as FoundationSettingsSchemaRegistry;
use FlexCMS\Panels\Http\Middleware\EnterPackmanPanel;
use FlexCMS\Panels\Laravel\FencedSavedViewRepository;
use FlexCMS\Panels\Laravel\SavedViewModuleReferences;
use FlexCMS\Panels\Registries\AppPlacementRegistry;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexCMS\Panels\Registries\SearchProviderRegistry;
use FlexCMS\Panels\Registries\SettingsSchemaRegistry;
use FlexCMS\Panels\Registries\SlotRegistry;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Panels\Security\FeatureGatedFilamentSurfaceGate;
use FlexCMS\Panels\Support\ThemeColorSanitizer;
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
        $this->app->singleton(SettingsSchemaRegistry::class, static fn (Container $app): SettingsSchemaRegistry => new SettingsSchemaRegistry(
            foundation: $app->bound(FoundationSettingsSchemaRegistry::class)
                ? $app->make(FoundationSettingsSchemaRegistry::class)
                : null,
        ));
        $this->app->singleton(SearchProviderRegistry::class);
        $this->app->singleton(AppPlacementRegistry::class);
        $this->app->singleton(PanelContributionRegistry::class, static fn (Container $app): PanelContributionRegistry => new PanelContributionRegistry(
            navigation: $app->make(NavigationRegistry::class),
            slots: $app->make(SlotRegistry::class),
            settingsSchemas: $app->make(SettingsSchemaRegistry::class),
            placements: $app->make(AppPlacementRegistry::class),
        ));

        if (interface_exists(FilamentSurfaceGate::class)) {
            $this->app->extend(
                FilamentSurfaceGate::class,
                static fn (FilamentSurfaceGate $gate, Container $app): FilamentSurfaceGate => $gate instanceof FeatureGatedFilamentSurfaceGate
                    ? $gate
                    : new FeatureGatedFilamentSurfaceGate($gate, $app->make(PanelContributionRegistry::class)),
            );
        }

        $this->app->register(PackmanPanelsServiceProvider::class);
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
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'corex-panels');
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
