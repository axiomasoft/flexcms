<?php

declare(strict_types=1);

namespace FlexStore\Storefront;

use App\Bridge\Boot\ProfileBootPlan;
use FlexStore\Storefront\Contracts\OfferSource;
use FlexStore\Storefront\Events\{CurlExchangeTransport, DeliveryContext, ExchangeTransport, OrderPlacedConsumer, OutboxDispatcher, SignedExchange};
use FlexStore\Storefront\Plugins\StorefrontPlugin;
use FlexStore\Storefront\Queries\ConfiguredOffers;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

class StorefrontServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(ProfileBootPlan::class)->assertProfile('store');
        require_once $this->app->basePath('packages/delivery/src/Trust/autoload.php');
        $this->mergeConfigFrom(dirname(__DIR__).'/config/storefront.php', 'storefront');
        $this->app['config']->set([
            'commerz.stock' => 'inventory',
            'commerz-inventory.unlinked_sellables' => 'unavailable',
            'commerz-sales.checkout.require_delivery' => true,
            'commerz-sales.checkout.multi_seller_split' => false,
            'commerz-sales.orders.payment_due_minutes' => null,
        ]);
        $this->app->bind(OfferSource::class, ConfiguredOffers::class);
        $this->app->bind('store.offer-grid', fn ($app) => $app->make(Queries\ListOffers::class));
        $this->app->bind('store.offer-grid.preview', fn ($app) =>
            fn (\FlexCMS\Sites\SiteScope $scope, \FlexCMS\Sites\Viewer $viewer): array =>
                $app->make(Queries\ListOffers::class)->forPreview($scope, $viewer));
        $this->app->singleton(DeliveryContext::class);
        $this->app->bind(ExchangeTransport::class, CurlExchangeTransport::class);
        $this->app->singleton(SignedExchange::class);
        $this->app->singleton(OrderPlacedConsumer::class);
        $this->app->singleton(OutboxDispatcher::class);
        ExtensionRegistrar::builtInFor($this->app, StorefrontPlugin::class);
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/views', 'storefront');
        $this->loadRoutesFrom(dirname(__DIR__).'/routes/web.php');
        $this->loadRoutesFrom(dirname(__DIR__).'/routes/api.php');
    }
}
