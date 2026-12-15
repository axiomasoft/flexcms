<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Schema\Console\SchemaCommand;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Laravel\SchemaExtensions;
use RuntimeException;

/**
 * Registers DeliverySchemaSets before SchemaSets singleton resolution and exposes the single
 * host CLI command `flexcms:schema`.
 */
final class DeliverySchemaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->resolved(SchemaSets::class)) {
            throw new RuntimeException('DeliverySchemaServiceProvider must register before SchemaSets is resolved.');
        }

        SchemaExtensions::registerProviders($this->app, DeliverySchemaSets::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([SchemaCommand::class]);
            });
        }
    }
}
