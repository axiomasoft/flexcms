<?php

declare(strict_types=1);

namespace FlexStore\StoredValue;

use Commerz\StoredValue\StoredValueServiceProvider as CommerzStoredValueServiceProvider;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use Illuminate\Support\ServiceProvider;

final class StoredValueServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (class_exists(CommerzStoredValueServiceProvider::class)) {
            $this->app->register(CommerzStoredValueServiceProvider::class);
        }
        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('store.stored-value');
            });
        }
    }
}
