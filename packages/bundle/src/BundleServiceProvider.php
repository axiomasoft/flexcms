<?php

declare(strict_types=1);

namespace FlexCMS\Bundle;

use FlexCMS\Bundle\Console\BundleExportCommand;
use FlexCMS\Bundle\Console\BundleImportCommand;
use FlexCMS\Bundle\Persistence\BundleJobRepository;
use FlexCMS\Bundle\SiteBundle\SiteBundleExporter;
use FlexCMS\Bundle\SiteBundle\SiteBundleImporter;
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
