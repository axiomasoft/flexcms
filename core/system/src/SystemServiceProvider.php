<?php

declare(strict_types=1);

namespace Flex\System;

use Flex\Foundation\Context\Contracts\ControlStoreIsolation;
use Flex\Foundation\Foundation\Contracts\DoctorCheck;
use Flex\Panels\Laravel\PanelContributions;
use Flex\Setup\Contracts\InstallationStore;
use Flex\Setup\Data\DeploymentOptions;
use Flex\System\Contracts\InstallationMarkerReader;
use Flex\System\Control\IndependentControlStore;
use Flex\System\Internal\StoredInstallationMarkerReader;
use Flex\System\Recovery\Console\ReconcileRecoveryCommand;
use Flex\System\Recovery\Console\VerifyRecoveryCommand;
use Flex\System\Recovery\ReplayRestrictions;
use Flex\System\Recovery\RotateRestoreEpoch;
use Flex\System\Release\Console\DoctorCommand;
use Flex\System\Release\Console\ReconcileReleaseCommand;
use Flex\System\Release\TrustRootsDoctorCheck;
use Flex\System\Release\WriteBarrier;
use Flex\System\Release\WriteBarrierMiddleware;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SystemServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IndependentControlStore::class, static fn (Application $app): IndependentControlStore => new IndependentControlStore($app->make(DeploymentOptions::class)->topologyPath));
        $this->app->alias(IndependentControlStore::class, ControlStoreIsolation::class);
        $this->app->singleton(WriteBarrier::class, static fn (Application $app): WriteBarrier => new WriteBarrier(
            configuredBarrierFile: $app->make(DeploymentOptions::class)->writeBarrierFile,
            failClosedWhenUnconfigured: $app->environment('production'),
        ));
        $this->app->singleton(TrustRootsDoctorCheck::class, static fn (Application $app): TrustRootsDoctorCheck => new TrustRootsDoctorCheck($app->make(DeploymentOptions::class)->trustRootsFile()));
        $this->app->tag([TrustRootsDoctorCheck::class], DoctorCheck::class);
        // ReconcileRecovery also supports standalone construction. In Laravel,
        // resolve both collections of module participants through the container.
        $this->app->bind(RotateRestoreEpoch::class);
        $this->app->bind(ReplayRestrictions::class);
        $this->app->bind(InstallationStore::class, SystemInstallationStore::class);
        $this->app->bind(InstallationMarkerReader::class, StoredInstallationMarkerReader::class);

        PanelContributions::register($this->app, SystemModule::class);

        SchemaExtensions::registerProviders($this->app, SystemSchemaSets::class);
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'flexcms-system');
        }
        if ($this->app->bound(Kernel::class)) {
            $kernel = $this->app->make(Kernel::class);
            $kernel->prependMiddleware(WriteBarrierMiddleware::class);
        }

        $app = $this->app;
        $dispatcher = $app->make(Dispatcher::class);
        $dispatcher->listen(JobProcessing::class, static function () use ($app): void {
            $app->make(WriteBarrier::class)->assertWritable();
        });
        $dispatcher->listen(CommandStarting::class, static function (CommandStarting $event) use ($app): void {
            $command = $event->command ?? '';
            if (in_array($command, ['flex:approvals:expire', 'flex:extensions:run', 'flex:events:work', 'flex:scheduler:sweep', 'flex:media:sweep', 'queue:work', 'queue:listen', 'schedule:run', 'schedule:work'], true)) {
                $app->make(WriteBarrier::class)->assertWritable();
            }
        });
        $dispatcher->listen(TransactionBeginning::class, static function () use ($app): void {
            if (! $app->resolved(WriteBarrier::class)) {
                return;
            }
            $barrier = $app->make(WriteBarrier::class);
            if ($barrier->inFlightHttpWrites() > 0) {
                $barrier->assertWritable();
            }
        });

        if ($this->app->runningInConsole()) {
            $dispatcher->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([
                    DoctorCommand::class,
                    VerifyRecoveryCommand::class,
                    ReconcileRecoveryCommand::class,
                    ReconcileReleaseCommand::class,
                ]);
            });
        }
    }
}
