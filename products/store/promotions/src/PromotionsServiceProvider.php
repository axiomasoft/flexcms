<?php

declare(strict_types=1);

namespace FlexStore\Promotions;

use Commerz\Promotions\PromotionsServiceProvider as CommerzPromotionsServiceProvider;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use Illuminate\Support\ServiceProvider;

final class PromotionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (class_exists(CommerzPromotionsServiceProvider::class)) {
            $this->app->register(CommerzPromotionsServiceProvider::class);
        }
        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('store.promotions');
            });
        }
    }
}
