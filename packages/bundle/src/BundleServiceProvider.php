<?php

declare(strict_types=1);

namespace Flex\Bundle;

use Flex\Bundle\Config\ArchiveLimitsConfigSection;
use Flex\Bundle\Console\BundleExportCommand;
use Flex\Bundle\Console\BundleImportCommand;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Foundation\Config\Laravel\Configuration;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class BundleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Configuration::register($this->app, new ArchiveLimitsConfigSection);
        SchemaExtensions::registerProviders($this->app, BundleSchemaSets::class);

        $this->app->scoped(BundleJobRepository::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                BundleExportCommand::class,
                BundleImportCommand::class,
            ]);
        }
    }
}
