<?php

declare(strict_types=1);

namespace Flex\Trust;

use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class TrustServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, TrustSchemaSets::class);
    }
}
