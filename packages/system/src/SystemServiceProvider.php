<?php

declare(strict_types=1);

namespace FlexCMS\System;

use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Setup\Contracts\InstallationStore;
use FlexCMS\System\Contracts\InstallationMarkerReader;
use FlexCMS\System\Control\IndependentControlStore;
use FlexCMS\System\Filament\SystemPanelContribution;
use FlexCMS\System\Internal\StoredInstallationMarkerReader;
use FlexCMS\System\Release\Console\DoctorCommand;
use FlexCMS\System\Release\WriteBarrier;
use FlexCMS\System\Release\WriteBarrierMiddleware;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SystemServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IndependentControlStore::class);
        $this->app->singleton(WriteBarrier::class);
        $this->app->bind(InstallationStore::class, SystemInstallationStore::class);
        $this->app->bind(InstallationMarkerReader::class, StoredInstallationMarkerReader::class);

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(SystemPanelContribution::contribution());
            });
        }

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

        $dispatcher = $this->app->make(Dispatcher::class);
        $dispatcher->listen(JobProcessing::class, static function (): void {
            (new WriteBarrier)->assertWritable();
        });
        $dispatcher->listen(CommandStarting::class, static function (CommandStarting $event): void {
            $command = $event->command ?? '';
            if (in_array($command, ['flex:extensions:run', 'queue:work', 'queue:listen', 'schedule:run', 'schedule:work'], true)) {
                (new WriteBarrier)->assertWritable();
            }
        });

        if ($this->app->runningInConsole()) {
            $dispatcher->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([DoctorCommand::class]);
            });
        }
    }
}
