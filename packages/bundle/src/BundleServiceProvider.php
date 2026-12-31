<?php

declare(strict_types=1);

namespace Flex\Bundle;

use Flex\Bundle\Console\BundleExportCommand;
use Flex\Bundle\Console\BundleImportCommand;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Bundle\SiteBundle\SiteBundleExporter;
use Flex\Bundle\SiteBundle\SiteBundleImporter;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class BundleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, BundleSchemaSets::class);

        $this->app->singleton(BundleJobRepository::class);
        $this->app->bind(SiteBundleExporter::class);
        $this->app->bind(SiteBundleImporter::class);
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
