<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules;

use FlexCMS\Foundation\Modules\Bridge\PackmanPluginBridge;
use FlexCMS\Foundation\Modules\Compiler\CompiledRegistryStore;
use FlexCMS\Foundation\Modules\Compiler\ConflictDetector;
use FlexCMS\Foundation\Modules\Compiler\DependencyGraphSolver;
use FlexCMS\Foundation\Modules\Compiler\ModuleCompiler;
use FlexCMS\Foundation\Modules\Console\ClearCompiledModulesCommand;
use FlexCMS\Foundation\Modules\Console\CompileModulesCommand;
use FlexCMS\Foundation\Modules\Console\RepairModuleCommand;
use FlexCMS\Foundation\Modules\Contracts\ModuleStateStore;
use FlexCMS\Foundation\Modules\Discovery\ModuleDiscoverer;
use FlexCMS\Foundation\Modules\Lifecycle\DatabaseModuleStateStore;
use FlexCMS\Foundation\Modules\Lifecycle\LifecycleLockStrategy;
use FlexCMS\Foundation\Modules\Lifecycle\TransactionalModuleManager;
use FlexCMS\Foundation\Modules\Middleware\EnsureModuleActive;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Plugins\Contracts\Registry\PluginInspector;

/**
 * Registers the compile-time Module SDK, offline compiler command (`flex:modules:compile`),
 * PG 17 lifecycle locks, Packman plugin bridge, and Octane-safe EnsureModuleActive middleware.
 */
final class ModulesServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->singletonIf(
            ModuleDiscoverer::class,
            static fn (Application $app): ModuleDiscoverer => new ModuleDiscoverer(
                installedJsonPath: $app->basePath('vendor/composer/installed.json'),
            ),
        );

        $this->app->singletonIf(DependencyGraphSolver::class, static fn (): DependencyGraphSolver => new DependencyGraphSolver);
        $this->app->singletonIf(ConflictDetector::class, static fn (): ConflictDetector => new ConflictDetector);
        $this->app->singletonIf(
            ModuleCompiler::class,
            static fn (Application $app): ModuleCompiler => new ModuleCompiler(
                solver: $app->make(DependencyGraphSolver::class),
                conflicts: $app->make(ConflictDetector::class),
            ),
        );
        $this->app->singletonIf(
            CompiledRegistryStore::class,
            static fn (Application $app): CompiledRegistryStore => new CompiledRegistryStore(
                path: $app->basePath('bootstrap/cache/flex-modules.php'),
            ),
        );

        $this->app->singletonIf(
            LifecycleLockStrategy::class,
            static fn (Application $app): LifecycleLockStrategy => new LifecycleLockStrategy(
                db: $app->bound('db') ? $app->make(DatabaseManager::class) : null,
            ),
        );

        $this->app->singletonIf(
            ModuleStateStore::class,
            static fn (Application $app): ModuleStateStore => new DatabaseModuleStateStore(
                db: $app->make(DatabaseManager::class),
            ),
        );

        $this->app->singletonIf(
            TransactionalModuleManager::class,
            static fn (Application $app): TransactionalModuleManager => new TransactionalModuleManager(
                locks: $app->make(LifecycleLockStrategy::class),
                stateStore: $app->make(ModuleStateStore::class),
            ),
        );

        $this->app->singletonIf(
            PackmanPluginBridge::class,
            static fn (Application $app): PackmanPluginBridge => new PackmanPluginBridge(
                inspector: $app->bound(PluginInspector::class) ? $app->make(PluginInspector::class) : null,
            ),
        );

        $this->app->singletonIf(
            EnsureModuleActive::class,
            static fn (Application $app): EnsureModuleActive => new EnsureModuleActive(
                stateStore: $app->make(ModuleStateStore::class),
            ),
        );
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CompileModulesCommand::class,
                ClearCompiledModulesCommand::class,
                RepairModuleCommand::class,
            ]);
        }

        $this->optimizes(
            optimize: 'flex:modules:compile',
            clear: 'flex:modules:clear',
            key: 'flex-modules',
        );

        if ($this->app->bound('router')) {
            $router = $this->app->make(Router::class);
            $router->aliasMiddleware('flex.module.active', EnsureModuleActive::class);
        }
    }
}
