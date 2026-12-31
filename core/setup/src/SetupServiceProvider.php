<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Schema\Contracts\VendorMigrationResolver;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\Http\ClosedInstallController;
use Flex\Setup\Release\BuildReleaseProfileCommand;
use Flex\Setup\Release\ReleaseProfile;
use Flex\Setup\Schema\SetupSchemaCommand;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SetupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SetupStepRepository::class);
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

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

        if (is_file($this->app->bootstrapPath(ReleaseProfile::FILE))) {
            $this->app->singleton(ProfileRuntimeContext::class, static fn (Application $app): ReleaseProfile => ReleaseProfile::load(
                $app,
                $app->bootstrapPath(),
                $app->make(Repository::class)->string('flexcms.release_profile_sha256', ''),
            ));
        }

        SchemaExtensions::registerProviders($this->app, SetupSchemaSets::class);
    }

    public function boot(): void
    {
        $this->app->make(Router::class)->any('/install', ClosedInstallController::class)->name('setup.install.closed');

        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([SetupSchemaCommand::class, InstallCommand::class, BuildReleaseProfileCommand::class]);
            });
        }
    }
}
