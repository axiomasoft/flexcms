<?php

declare(strict_types=1);

namespace FlexStore\Core;

use Commerz\CommerzServiceProvider;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Schema\Contracts\VendorMigrationResolver;
use FlexStore\Core\Contracts\OfferSource;
use FlexStore\Core\Contracts\PathAvailabilityChecker;
use FlexStore\Core\Contracts\StoreContextResolver;
use FlexStore\Core\Contracts\StoreInstallationProvider;
use FlexStore\Core\Events\CurlExchangeTransport;
use FlexStore\Core\Events\DeliveryContext;
use FlexStore\Core\Events\ExchangeTransport;
use FlexStore\Core\Events\OrderPlacedConsumer;
use FlexStore\Core\Events\OutboxDispatcher;
use FlexStore\Core\Events\SignedExchange;
use FlexStore\Core\Filament\StoreCorePanelContribution;
use FlexStore\Core\Health\ReceiverLagHealthProbe;
use FlexStore\Core\Plugins\StoreCorePlugin;
use FlexStore\Core\Queries\ConfiguredOffers;
use FlexStore\Core\Schema\CommerzMigrationResolver;
use FlexStore\Core\Support\AllowAllPathsChecker;
use FlexStore\Core\Support\StandaloneContextResolver;
use FlexStore\Core\Support\StandaloneInstallationProvider;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

final class StoreCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! class_exists(CommerzServiceProvider::class)) {
            throw new \RuntimeException('Commerz package is required when StoreCoreServiceProvider is enabled.');
        }

        $this->mergeConfigFrom(__DIR__.'/../config/store.php', 'store');
        $this->app->make(ConfigRepository::class)->set([
            'commerz.stock' => 'inventory',
            'commerz-inventory.unlinked_sellables' => 'unavailable',
            'commerz-sales.checkout.require_delivery' => true,
            'commerz-sales.checkout.multi_seller_split' => false,
            'commerz-sales.orders.payment_due_minutes' => null,
        ]);

        $this->app->bindIf(StoreInstallationProvider::class, StandaloneInstallationProvider::class);
        $this->app->bindIf(PathAvailabilityChecker::class, AllowAllPathsChecker::class);
        $this->app->bindIf(StoreContextResolver::class, StandaloneContextResolver::class);
        $this->app->bindIf(OfferSource::class, ConfiguredOffers::class);

        $this->app->singleton(DeliveryContext::class);
        $this->app->bind(ExchangeTransport::class, CurlExchangeTransport::class);
        $this->app->singleton(SignedExchange::class);
        $this->app->singleton(OrderPlacedConsumer::class);
        $this->app->singleton(OutboxDispatcher::class);
        $this->app->singleton(ReceiverLagHealthProbe::class);

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('store');
                $registry->register(StoreCorePanelContribution::contribution());
            });
        }

        if (interface_exists(VendorMigrationResolver::class)) {
            $this->app->singleton(CommerzMigrationResolver::class);
            $this->app->tag(CommerzMigrationResolver::class, VendorMigrationResolver::class);
        }

        ExtensionRegistrar::builtInFor($this->app, StoreCorePlugin::class);
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'store-core');
        }
        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
            $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        }
    }
}
