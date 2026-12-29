<?php

declare(strict_types=1);

namespace Examples\PickupDemo;

use Examples\PickupDemo\Publication\PickupPointsApiProjector;
use Examples\PickupDemo\Publication\PickupPointsPreviewProvider;
use Examples\PickupDemo\Publication\PickupPointsSnapshotProvider;
use FlexCMS\Content\Contracts\BlockPreviewProvider;
use FlexCMS\Content\Preview\BlockPreviewRegistry;
use FlexCMS\Publication\BlockApiProjectorRegistry;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\BlockApiProjector;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

/**
 * Registers Studio Pickup's SchemaSetProvider and optional Content/Publication extension providers.
 * Never loads migrations via loadMigrationsFrom() and never runs DDL in a web process.
 */
final class PickupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, ...(new PickupModule)->schemaSetProviders());

        if (interface_exists(BlockPreviewProvider::class) && class_exists(BlockPreviewRegistry::class)) {
            $this->app->afterResolving(BlockPreviewRegistry::class, static function (BlockPreviewRegistry $registry): void {
                $registry->register(new PickupPointsPreviewProvider);
            });
        }
        if (interface_exists(BlockSnapshotProvider::class) && class_exists(BlockSnapshotRegistry::class)) {
            $this->app->afterResolving(BlockSnapshotRegistry::class, static function (BlockSnapshotRegistry $registry, Application $app): void {
                $reader = $app->bound(Queries\ListPickupPoints::class) ? $app->make(Queries\ListPickupPoints::class) : null;
                $registry->register(new PickupPointsSnapshotProvider($reader));
            });
        }
        if (interface_exists(BlockApiProjector::class) && class_exists(BlockApiProjectorRegistry::class)) {
            $this->app->afterResolving(BlockApiProjectorRegistry::class, static function (BlockApiProjectorRegistry $registry): void {
                $registry->register(new PickupPointsApiProjector);
            });
        }
    }
}
