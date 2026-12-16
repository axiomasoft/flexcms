<?php

declare(strict_types=1);

namespace Studio\Pickup;

use Illuminate\Support\ServiceProvider;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

/**
 * Registers Studio Pickup's SchemaSetProvider only.
 * Never loads migrations via loadMigrationsFrom() and never runs DDL in a web process.
 */
final class PickupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag((new PickupModule())->schemaSetProviders(), SchemaSetProvider::class);
    }
}
