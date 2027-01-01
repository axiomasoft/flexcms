<?php

declare(strict_types=1);

namespace Flex\AdminKit;

use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Flex\Access\Contracts\AccessChecker;
use Flex\AdminKit\Assets\AdminAssetRegistry;
use Flex\AdminKit\Config\PanelBrandSection;
use Flex\AdminKit\Console\MakeAdminPageCommand;
use Flex\AdminKit\Console\MakeModuleCommand;
use Flex\AdminKit\Console\PublishAdminAssetsCommand;
use Flex\AdminKit\Foundation\FormSlotCoordinator;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Registries\SlotRegistry;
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
        Configuration::register($this->app, new PanelBrandSection);
        $this->app->singleton(AdminAssetRegistry::class, static function (Container $app): AdminAssetRegistry {
            $bootstrapPath = $app->bound('path.bootstrap') ? $app->make('path.bootstrap') : null;
            $manifestPath = is_string($bootstrapPath) && $bootstrapPath !== ''
                ? $bootstrapPath.'/cache/flex-admin-assets.php'
                : null;

            return new AdminAssetRegistry($manifestPath);
        });

        $this->app->scoped(FormSlotCoordinator::class, static fn (Container $app): FormSlotCoordinator => new FormSlotCoordinator(
            slots: $app->make(SlotRegistry::class),
            container: $app,
            events: $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
            featureChecker: static fn (string $feature): bool => $app->make(PanelContributionRegistry::class)->hasFeature($feature),
            permissionChecker: static fn (string $permission): bool => self::currentPrincipalMay($app, $permission),
            panelId: self::currentPanelId($app),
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
                static function (): HtmlString {
                    $container = app();
                    $registry = $container->make(AdminAssetRegistry::class);
                    $panelId = self::currentPanelId($container);
                    $nonce = self::currentCspNonce($container);
                    $store = $container->bound(CompiledRegistryStore::class)
                        ? $container->make(CompiledRegistryStore::class)
                        : null;
                    $compiledModules = $registry->resolveCompiledModuleIds($store);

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

    /** Asks the same authority as the operation behind a slot, so a slot is offered exactly when its save may succeed. */
    private static function currentPrincipalMay(Container $container, string $permission): bool
    {
        $principal = match (true) {
            $container->bound(Principal::class) => $container->make(Principal::class),
            $container->bound('auth') => $container->make('auth')->guard()->user(),
            default => null,
        };
        $separator = strrpos($permission, '.');

        return $principal instanceof Principal
            && $separator !== false
            && $container->make(AccessChecker::class)->allowed(
                $principal,
                substr($permission, 0, $separator),
                substr($permission, $separator + 1),
            );
    }

    private static function currentPanelId(Container $container): string
    {
        if (class_exists(Filament::class) && $container->bound('filament')) {
            $panel = Filament::getCurrentPanel();
            if ($panel !== null) {
                return $panel->getId();
            }
        }

        return 'admin';
    }

    private static function currentCspNonce(Container $container): ?string
    {
        if (class_exists(Vite::class) && $container->bound(\Illuminate\Foundation\Vite::class)) {
            $nonce = Vite::cspNonce();

            return is_string($nonce) && $nonce !== '' ? $nonce : null;
        }

        return null;
    }
}
