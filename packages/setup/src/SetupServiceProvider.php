<?php

declare(strict_types=1);

namespace FlexCMS\Setup;

use FlexCMS\Schema\Contracts\VendorMigrationResolver;
use FlexCMS\Setup\Schema\SetupSchemaCommand;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SetupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SetupStepRepository::class);

        $config = $this->app->make(Repository::class);
        $legacyTags = $config->get('corex-schema.legacy_resolver_tags', []);
        if (! is_array($legacyTags)) {
            $legacyTags = [];
        }
        $legacyTag = VendorMigrationResolver::class;
        if (! in_array($legacyTag, $legacyTags, true)) {
            $legacyTags[] = $legacyTag;
            $config->set('corex-schema.legacy_resolver_tags', $legacyTags);
        }

        SchemaExtensions::registerProviders($this->app, SetupSchemaSets::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([SetupSchemaCommand::class, InstallCommand::class]);
            });
        }
    }
}
