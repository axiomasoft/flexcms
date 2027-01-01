<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Setup\Config\DeploymentSection;
use Flex\Setup\Contracts\HomePublisher;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\Data\DeploymentOptions;
use Flex\Setup\Http\ClosedInstallController;
use Flex\Setup\Release\BuildReleaseProfileCommand;
use Flex\Setup\Release\ReleaseProfile;
use Flex\Setup\Schema\SetupSchemaCommand;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as LaravelApplication;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SetupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Configuration::register($this->app, new DeploymentSection);
        $this->app->singleton(SetupStepRepository::class);
        $this->app->singleton(SyncRestoreEpoch::class, static fn (LaravelApplication $app): SyncRestoreEpoch => new SyncRestoreEpoch(
            static function (string $epoch) use ($app): void {
                $app->make(Repository::class)->set('flexcms.restore_epoch', $epoch);
                $app->forgetInstance(ConfiguredInstallation::class);
            },
        ));

        // A publisher may retain a ConnectionInterface. Resolve it only after the
        // planner has replaced the DDL login and bound the site's runtime context.
        $this->app->bind(HomePublisher::FACTORY, static fn (Application $app): Closure => static fn (): HomePublisher => $app->make(HomePublisher::class));

        $this->app->scoped(InstallerAuthority::class);
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

        if (is_file($this->app->bootstrapPath(ReleaseProfile::FILE))) {
            $this->app->singleton(ProfileRuntimeContext::class, static fn (Application $app): ReleaseProfile => ReleaseProfile::load(
                $app,
                $app->bootstrapPath(),
                $app->make(DeploymentOptions::class)->releaseProfileSha256,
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
