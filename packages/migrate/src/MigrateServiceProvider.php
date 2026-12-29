<?php

declare(strict_types=1);

namespace FlexCMS\Migrate;

use FlexCMS\Migrate\Importers\BitrixImporter;
use FlexCMS\Migrate\Importers\CommerceMl1cImporter;
use FlexCMS\Migrate\Importers\WordPressWxrImporter;
use FlexCMS\Migrate\Persistence\MigrationJobRepository;
use FlexCMS\Migrate\SiteBundle\SiteBundleExporter;
use FlexCMS\Migrate\SiteBundle\SiteBundleImporter;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class MigrateServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);

        $this->app->singleton(MigrationJobRepository::class);
        $this->app->bind(SiteBundleExporter::class);
        $this->app->bind(SiteBundleImporter::class);
        $this->app->bind(WordPressWxrImporter::class);
        $this->app->bind(BitrixImporter::class);
        $this->app->bind(CommerceMl1cImporter::class);
    }
}
