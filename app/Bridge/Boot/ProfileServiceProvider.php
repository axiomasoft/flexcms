<?php
declare(strict_types=1);
namespace App\Bridge\Boot;

use Filament\Facades\Filament;
use Filament\Panel;
use Packman\Filament\PackmanFilamentPlugin;
use Illuminate\Support\ServiceProvider;
use Packman\Modules\Contracts\Lifecycle\{ModuleActivationGate, ModuleLifecycle};
use RuntimeException;

final class ProfileServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $plan = $this->app->make(ProfileBootPlan::class);
        foreach (['corex','corex-access','packman','modules'] as $key) {
            if (!$this->app['config']->has($key)) {
                throw new RuntimeException("missing config $key");
            }
        }
        foreach ([ModuleActivationGate::class, ModuleLifecycle::class] as $contract) {
            if ($this->app->resolved($contract)) {
                throw new RuntimeException("early resolve $contract");
            }
        }
        foreach ($plan->providers() as $class) {
            $this->app->register($class);
        }
        Filament::registerPanel(Panel::make()->id('admin')->path('admin')
            ->plugin(PackmanFilamentPlugin::make()->guardPanel('admin')->enforce()));
    }

    public function boot(): void
    {
        foreach ([ModuleActivationGate::class, ModuleLifecycle::class] as $contract) {
            if (!$this->app->bound($contract)) {
                throw new RuntimeException("missing binding $contract");
            }
        }
    }
}
