<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge;

use FlexCMS\Content\Contracts\BlockPreviewProvider;
use FlexCMS\Content\Preview\BlockPreviewRegistry;
use FlexCMS\Migrate\Contracts\CatalogProductSink;
use FlexCMS\Publication\BlockApiProjectorRegistry;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\BlockApiProjector;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use FlexCMS\Publication\Contracts\ReservedSubtreeContributor;
use FlexCMS\Publication\ReservedSubtreeRegistry;
use FlexCMS\Site\Capabilities\SiteCapabilities;
use FlexCMS\System\Release\Contracts\HealthProbeContributor;
use FlexStore\CmsBridge\Adapters\CmsInstallationProvider;
use FlexStore\CmsBridge\Adapters\CmsPathAvailabilityChecker;
use FlexStore\CmsBridge\Adapters\CmsStoreContextResolver;
use FlexStore\CmsBridge\Health\CmsReceiverLagHealthContributor;
use FlexStore\CmsBridge\Migrate\CommerzCatalogProductSink;
use FlexStore\CmsBridge\Publication\OfferGridApiProjector;
use FlexStore\CmsBridge\Publication\OfferGridPreviewProvider;
use FlexStore\CmsBridge\Publication\OfferGridSnapshotProvider;
use FlexStore\CmsBridge\Publication\ShopReservedSubtreeContributor;
use FlexStore\Core\Contracts\PathAvailabilityChecker;
use FlexStore\Core\Contracts\StoreContextResolver;
use FlexStore\Core\Contracts\StoreInstallationProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class StoreCmsBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(StoreInstallationProvider::class, CmsInstallationProvider::class);
        $this->app->bind(PathAvailabilityChecker::class, CmsPathAvailabilityChecker::class);
        $this->app->bind(StoreContextResolver::class, CmsStoreContextResolver::class);

        if (interface_exists(CatalogProductSink::class)) {
            $this->app->singleton(CatalogProductSink::class, CommerzCatalogProductSink::class);
        }

        if (class_exists(SiteCapabilities::class)) {
            $this->app->afterResolving(SiteCapabilities::class, static function (SiteCapabilities $capabilities): void {
                $capabilities->enable('commerce');
            });
            if ($this->app->resolved(SiteCapabilities::class)) {
                $this->app->make(SiteCapabilities::class)->enable('commerce');
            }
        }

        if (interface_exists(HealthProbeContributor::class)) {
            $this->app->singleton(CmsReceiverLagHealthContributor::class);
            $this->app->tag(CmsReceiverLagHealthContributor::class, HealthProbeContributor::class);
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
    }
}
