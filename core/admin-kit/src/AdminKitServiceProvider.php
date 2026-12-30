<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit;

use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use FlexCMS\AdminKit\Assets\AdminAssetRegistry;
use FlexCMS\AdminKit\Console\MakeAdminPageCommand;
use FlexCMS\AdminKit\Console\MakeModuleCommand;
use FlexCMS\AdminKit\Console\PublishAdminAssetsCommand;
use FlexCMS\AdminKit\Foundation\FormSlotCoordinator;
use FlexCMS\Foundation\Modules\Compiler\CompiledRegistryStore;
use FlexCMS\Foundation\Modules\Data\ModuleDescriptor;
use FlexCMS\Panels\Registries\SlotRegistry;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use Override;

final class AdminKitServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->singleton(AdminAssetRegistry::class, static function (Container $app): AdminAssetRegistry {
            $bootstrapPath = $app->bound('path.bootstrap') ? $app->make('path.bootstrap') : null;
            $manifestPath = is_string($bootstrapPath) && $bootstrapPath !== ''
                ? $bootstrapPath.'/cache/flex-admin-assets.php'
                : null;

            return new AdminAssetRegistry($manifestPath);
        });

        $this->app->singleton(FormSlotCoordinator::class, static fn (Container $app): FormSlotCoordinator => new FormSlotCoordinator(
            slots: $app->make(SlotRegistry::class),
            container: $app,
            events: $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
        ));
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'flex-admin-kit');
        }

        if (class_exists(FilamentView::class) && class_exists(PanelsRenderHook::class)) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::HEAD_END,
                function (): HtmlString {
                    $registry = $this->app->make(AdminAssetRegistry::class);
                    $panelId = $this->currentPanelId();
                    $nonce = $this->currentCspNonce();
                    $compiledModules = $this->compiledModuleIds();

                    return new HtmlString($registry->renderHeadTags($panelId, $nonce, $compiledModules));
                },
            );
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                PublishAdminAssetsCommand::class,
                MakeModuleCommand::class,
                MakeAdminPageCommand::class,
            ]);
        }
    }

    private function currentPanelId(): string
    {
        if (class_exists(Filament::class) && $this->app->bound('filament')) {
            $panel = Filament::getCurrentPanel();
            if ($panel !== null) {
                return $panel->getId();
            }
        }

        return 'admin';
    }

    private function currentCspNonce(): ?string
    {
        if (class_exists(Vite::class) && $this->app->bound(\Illuminate\Foundation\Vite::class)) {
            $nonce = Vite::cspNonce();

            return is_string($nonce) && $nonce !== '' ? $nonce : null;
        }

        return null;
    }

    /** @return list<string>|null */
    private function compiledModuleIds(): ?array
    {
        if (! $this->app->bound(CompiledRegistryStore::class)) {
            return null;
        }
        $store = $this->app->make(CompiledRegistryStore::class);
        if (! is_file($store->path())) {
            return null;
        }

        return array_map(
            static fn (ModuleDescriptor $m): string => $m->name,
            $store->load()->modules,
        );
    }
}
