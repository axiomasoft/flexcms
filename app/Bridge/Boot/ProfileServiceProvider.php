<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use App\Bridge\Admin\AdminPanel;
use App\Bridge\Admin\RequireSite;
use App\Bridge\Admin\SitePanel;
use App\Bridge\Admin\SiteRoutes;
use Filament\Facades\Filament;
use Filament\Panel;
use FlexCMS\Delivery\Release\DeploymentHealth;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Delivery\Schema\DeliverySchemaServiceProvider;
use FlexCMS\Render\BlockCompilePolicy;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\SitesServiceProvider;
use Illuminate\Queue\Events\WorkerStarting;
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
        if ($plan->profile !== 'store') {
            foreach (array_keys($this->app['config']->all()) as $key) {
                if ($key === 'storefront' || preg_match('/^commerz\b/i', (string) $key)) {
                    throw new RuntimeException("foreign Store config cache: $key");
                }
            }
        }
        foreach (['corex', 'corex-access', 'packman', 'modules'] as $key) {
            if (! $this->app['config']->has($key)) {
                throw new RuntimeException("missing config $key");
            }
        }
        if (! $this->app['config']->has('packman.schema.auto_load_migrations')) {
            $this->app['config']->set('packman.schema.auto_load_migrations', false);
        }
        foreach ([ModuleActivationGate::class, ModuleLifecycle::class] as $contract) {
            if ($this->app->resolved($contract)) {
                throw new RuntimeException("early resolve $contract");
            }
        }
        if (! class_exists(ProfileRuntimeContextAdapter::class, false) && is_file(__DIR__.'/ProfileRuntimeContextAdapter.php')) {
            require_once __DIR__.'/ProfileRuntimeContextAdapter.php';
        }
        $this->app->bind(ProfileRuntimeContext::class, static fn ($app) => new ProfileRuntimeContextAdapter($app));
        if (class_exists(BlockCompilePolicy::class)) {
            $forbidden = $plan->profile === 'store' ? [] : ['Commerz\\', 'FlexStore\\Storefront\\'];
            $this->app->singleton(BlockCompilePolicy::class, static fn () => new BlockCompilePolicy($forbidden));
        }
        $this->app->register(SitesServiceProvider::class);
        foreach ($plan->providers() as $class) {
            $this->app->register($class);
        }
        $this->app->getProvider(SitesServiceProvider::class)->bindContext();
        if (is_dir($this->app->basePath('packages/delivery/src/Schema'))) {
            $this->app->register(DeliverySchemaServiceProvider::class);
        }
        if ($plan->release !== []) {
            require_once __DIR__.'/CurrentHost.php';
            CurrentHost::register($this->app, $plan);
        }
        $this->app->make(PanelRegistry::class)->register(AdminPanel::class);
        Filament::registerPanel(SitePanel::configure(Panel::make()->default()->id('admin')->path('admin')));
    }

    public function boot(): void
    {
        if ($this->app->bound('view') && is_dir($this->app->basePath('app/Filament/views'))) {
            $this->app['view']->addLocation($this->app->basePath('app/Filament/views'));
        }
        if ($this->app->bound('router')) {
            $this->app['router']->aliasMiddleware('flexcms.admin.site', RequireSite::class);
        }
        $isRelease = $this->app->make(ProfileBootPlan::class)->release !== [];
        if ($isRelease) {
            // The release host boots without withRouting(). Providers can name routes after adding them.
            $this->app->booted(static function ($app): void {
                $app['router']->getRoutes()->refreshNameLookups();
            });
        }
        if (PHP_SAPI === 'cli' && $isRelease) {
            $this->app['events']->listen(WorkerStarting::class, static function () {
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
