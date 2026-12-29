<?php

declare(strict_types=1);

namespace FlexStore\Storefront;

use Commerz\CommerzServiceProvider;
use CoreX\Panels\Registry\PanelContributionRegistry;
use CoreX\Schema\Contracts\VendorMigrationResolver;
use FlexCMS\Content\Contracts\BlockPreviewProvider;
use FlexCMS\Content\Preview\BlockPreviewRegistry;
use FlexCMS\Publication\BlockApiProjectorRegistry;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\BlockApiProjector;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use FlexCMS\Publication\Contracts\ReservedSubtreeContributor;
use FlexCMS\Publication\ReservedSubtreeRegistry;
use FlexCMS\Setup\Contracts\SetupStepContributor;
use FlexCMS\Sites\Capabilities\SiteCapabilities;
use FlexCMS\Sites\Contracts\ModulePermissionContributor;
use FlexCMS\Sites\Contracts\SiteChannelValidator;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\System\Release\Contracts\HealthProbeContributor;
use FlexStore\Storefront\Capabilities\StoreChannelValidator;
use FlexStore\Storefront\Capabilities\StorePermissionContributor;
use FlexStore\Storefront\Contracts\OfferSource;
use FlexStore\Storefront\Events\CurlExchangeTransport;
use FlexStore\Storefront\Events\DeliveryContext;
use FlexStore\Storefront\Events\ExchangeTransport;
use FlexStore\Storefront\Events\OrderPlacedConsumer;
use FlexStore\Storefront\Events\OutboxDispatcher;
use FlexStore\Storefront\Events\SignedExchange;
use FlexStore\Storefront\Filament\StorefrontPanelContribution;
use FlexStore\Storefront\Health\ReceiverLagHealthProbe;
use FlexStore\Storefront\Installation\StorefrontInstallStep;
use FlexStore\Storefront\Plugins\StorefrontPlugin;
use FlexStore\Storefront\Publication\OfferGridApiProjector;
use FlexStore\Storefront\Publication\OfferGridPreviewProvider;
use FlexStore\Storefront\Publication\OfferGridSnapshotProvider;
use FlexStore\Storefront\Publication\ShopReservedSubtreeContributor;
use FlexStore\Storefront\Queries\ConfiguredOffers;
use FlexStore\Storefront\Schema\CommerzMigrationResolver;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

class StorefrontServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! class_exists(CommerzServiceProvider::class)) {
            throw new \RuntimeException('Commerz package is required when StorefrontServiceProvider is enabled.');
        }

        $this->mergeConfigFrom(__DIR__.'/../config/storefront.php', 'storefront');
        $this->app->make(ConfigRepository::class)->set([
            'commerz.stock' => 'inventory',
            'commerz-inventory.unlinked_sellables' => 'unavailable',
            'commerz-sales.checkout.require_delivery' => true,
            'commerz-sales.checkout.multi_seller_split' => false,
            'commerz-sales.orders.payment_due_minutes' => null,
        ]);
        $this->app->bind(OfferSource::class, ConfiguredOffers::class);
        $this->app->bind('store.offer-grid', static fn (Application $app): Queries\ListOffers => $app->make(Queries\ListOffers::class));
        $this->app->bind('store.offer-grid.preview', static fn (Application $app): \Closure => static fn (SiteScope $scope, Viewer $viewer): array => $app->make(Queries\ListOffers::class)->forPreview($scope, $viewer));
        $this->app->singleton(DeliveryContext::class);
        $this->app->bind(ExchangeTransport::class, CurlExchangeTransport::class);
        $this->app->singleton(SignedExchange::class);
        $this->app->singleton(OrderPlacedConsumer::class);
        $this->app->singleton(OutboxDispatcher::class);

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('store');
                $registry->register(StorefrontPanelContribution::contribution());
            });
        }

        if (class_exists(SiteCapabilities::class)) {
            $this->app->afterResolving(SiteCapabilities::class, static function (SiteCapabilities $capabilities): void {
                $capabilities->enable('commerce');
            });
            if ($this->app->resolved(SiteCapabilities::class)) {
                $this->app->make(SiteCapabilities::class)->enable('commerce');
            }
        }
        if (interface_exists(ModulePermissionContributor::class)) {
            $this->app->singleton(StorePermissionContributor::class);
            $this->app->tag(StorePermissionContributor::class, ModulePermissionContributor::class);
        }
        if (interface_exists(SiteChannelValidator::class)) {
            $this->app->singleton(SiteChannelValidator::class, StoreChannelValidator::class);
        }
        if (interface_exists(SetupStepContributor::class)) {
            $this->app->bind(StorefrontInstallStep::class);
            $this->app->tag(StorefrontInstallStep::class, SetupStepContributor::class);
        }
        if (interface_exists(HealthProbeContributor::class)) {
            $this->app->singleton(ReceiverLagHealthProbe::class, static fn (Application $app): ReceiverLagHealthProbe => new ReceiverLagHealthProbe($app));
            $this->app->tag(ReceiverLagHealthProbe::class, HealthProbeContributor::class);
        }
        if (interface_exists(VendorMigrationResolver::class)) {
            $this->app->singleton(CommerzMigrationResolver::class);
            $this->app->tag(CommerzMigrationResolver::class, VendorMigrationResolver::class);
        }
        if (interface_exists(BlockPreviewProvider::class) && class_exists(BlockPreviewRegistry::class)) {
            $this->app->afterResolving(BlockPreviewRegistry::class, static function (BlockPreviewRegistry $registry, Application $app): void {
                $registry->register($app->make(OfferGridPreviewProvider::class));
            });
        }
        if (interface_exists(BlockSnapshotProvider::class) && class_exists(BlockSnapshotRegistry::class)) {
            $this->app->afterResolving(BlockSnapshotRegistry::class, static function (BlockSnapshotRegistry $registry, Application $app): void {
                $registry->register($app->make(OfferGridSnapshotProvider::class));
            });
        }
        if (interface_exists(BlockApiProjector::class) && class_exists(BlockApiProjectorRegistry::class)) {
            $this->app->afterResolving(BlockApiProjectorRegistry::class, static function (BlockApiProjectorRegistry $registry): void {
                $registry->register(new OfferGridApiProjector);
            });
        }
        if (interface_exists(ReservedSubtreeContributor::class) && class_exists(ReservedSubtreeRegistry::class)) {
            $this->app->afterResolving(ReservedSubtreeRegistry::class, static function (ReservedSubtreeRegistry $registry): void {
                $registry->register(new ShopReservedSubtreeContributor);
            });
        }

        ExtensionRegistrar::builtInFor($this->app, StorefrontPlugin::class);
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../views', 'storefront');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
    }
}
