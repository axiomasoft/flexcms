<?php

declare(strict_types=1);

namespace FlexStore\Subscriptions;

use Commerz\Subscriptions\SubscriptionsServiceProvider as CommerzSubscriptionsServiceProvider;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use Illuminate\Support\ServiceProvider;

final class SubscriptionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (class_exists(CommerzSubscriptionsServiceProvider::class)) {
            $this->app->register(CommerzSubscriptionsServiceProvider::class);
        }
        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('store.subscriptions');
            });
        }
    }
}
