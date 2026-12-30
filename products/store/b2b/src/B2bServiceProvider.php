<?php

declare(strict_types=1);

namespace FlexStore\B2b;

use Commerz\B2b\B2bServiceProvider as CommerzB2bServiceProvider;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use Illuminate\Support\ServiceProvider;

final class B2bServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (class_exists(CommerzB2bServiceProvider::class)) {
            $this->app->register(CommerzB2bServiceProvider::class);
        }
        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('store.b2b');
            });
        }
    }
}
