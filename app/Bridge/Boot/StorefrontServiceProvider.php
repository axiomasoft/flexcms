<?php
declare(strict_types=1);
namespace App\Bridge\Boot;

use Illuminate\Support\ServiceProvider;

final class StorefrontServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(ProfileBootPlan::class)->assertProfile('store');
        $this->app['config']->set('storefront.testMode', true);
    }
}
