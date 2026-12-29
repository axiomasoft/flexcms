<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use App\Bridge\Admin\AdminPanel;
use App\Bridge\Admin\RequireSite;
use App\Bridge\Admin\SitePanel;
use App\Bridge\Admin\SiteRoutes;
use Filament\Facades\Filament;
use Filament\Panel;
use FlexCMS\Render\BlockCompilePolicy;
use FlexCMS\Setup\SetupServiceProvider;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\SitesServiceProvider;
use FlexCMS\System\Release\DeploymentHealth;
use FlexCMS\System\Release\WriteBarrier;
use FlexCMS\System\SystemServiceProvider;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use RuntimeException;

final class ProfileServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $plan = $this->app->make(ProfileBootPlan::class);
        $config = $this->app->make(ConfigRepository::class);
        if ($plan->profile !== 'store') {
            foreach (array_keys($config->all()) as $configKey) {
                if ($configKey === 'storefront' || preg_match('/^commerz\b/i', $configKey) === 1) {
                    throw new RuntimeException("foreign Store config cache: $configKey");
                }
            }
        }
        foreach (['corex', 'corex-access', 'packman', 'modules'] as $requiredKey) {
            if (! $config->has($requiredKey)) {
                throw new RuntimeException("missing config $requiredKey");
            }
        }
        if (! $config->has('packman.schema.auto_load_migrations')) {
            $config->set('packman.schema.auto_load_migrations', false);
        }
        foreach ([ModuleActivationGate::class, ModuleLifecycle::class] as $contract) {
            if ($this->app->resolved($contract)) {
                throw new RuntimeException("early resolve $contract");
            }
        }
        if (! class_exists(ProfileRuntimeContextAdapter::class, false) && is_file(__DIR__.'/ProfileRuntimeContextAdapter.php')) {
            require_once __DIR__.'/ProfileRuntimeContextAdapter.php';
        }
        $this->app->bind(ProfileRuntimeContext::class, static fn (ApplicationContract $app): ProfileRuntimeContextAdapter => new ProfileRuntimeContextAdapter($app));
        if (class_exists(BlockCompilePolicy::class)) {
            $forbidden = $plan->profile === 'store' ? [] : ['Commerz\\', 'FlexStore\\Storefront\\'];
            $this->app->singleton(BlockCompilePolicy::class, static fn (): BlockCompilePolicy => new BlockCompilePolicy($forbidden));
        }
        $this->app->register(SitesServiceProvider::class);
        foreach ($plan->providers() as $class) {
            $this->app->register($class);
        }
        if ($this->app instanceof Application) {
            $sitesProvider = $this->app->getProvider(SitesServiceProvider::class);
            if ($sitesProvider instanceof SitesServiceProvider) {
                $sitesProvider->bindContext();
            }
        }
        if (is_dir($this->app->basePath('packages/setup/src'))) {
            $this->app->register(SetupServiceProvider::class);
        }
        if (is_dir($this->app->basePath('packages/system/src'))) {
            $this->app->register(SystemServiceProvider::class);
        }
        if ($plan->release !== [] && $this->app instanceof Application) {
            require_once __DIR__.'/CurrentHost.php';
            CurrentHost::register($this->app, $plan);
        }
        $this->app->make(PanelRegistry::class)->register(AdminPanel::class);
        Filament::registerPanel(SitePanel::configure(Panel::make()->default()->id('admin')->path('admin')));
    }

    public function boot(): void
    {
        if ($this->app->bound('view') && is_dir($this->app->basePath('app/Filament/views'))) {
            $this->app->make('view')->addLocation($this->app->basePath('app/Filament/views'));
        }
        if ($this->app->bound('router')) {
            $this->app->make(Router::class)->aliasMiddleware('flexcms.admin.site', RequireSite::class);
        }
        $isRelease = $this->app->make(ProfileBootPlan::class)->release !== [];
        if ($isRelease) {
            // The release host boots without withRouting(). Providers can name routes after adding them.
            $this->app->booted(static function (ApplicationContract $app): void {
                $app->make(Router::class)->getRoutes()->refreshNameLookups();
            });
        }
        if (PHP_SAPI === 'cli' && $isRelease) {
            $this->app->make(Dispatcher::class)->listen(WorkerStarting::class, static function (): void {
                $file = (new WriteBarrier)->resolveBarrierFile();
                if ($file !== null && function_exists('cli_set_process_title')) {
                    cli_set_process_title(DeploymentHealth::workerTitle(
                        (string) getenv('PROFILE_PLAN_SHA256'), $file));
                }
            });
        }
        SiteRoutes::register();
        foreach ([ModuleActivationGate::class, ModuleLifecycle::class] as $contract) {
            if (! $this->app->bound($contract)) {
                throw new RuntimeException("missing binding $contract");
            }
        }
    }
}
