<?php

declare(strict_types=1);

namespace Flex\System;

use Flex\Foundation\Context\Contracts\ControlStoreIsolation;
use Flex\Foundation\Foundation\Contracts\DoctorCheck;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Setup\Contracts\InstallationStore;
use Flex\System\Contracts\InstallationMarkerReader;
use Flex\System\Control\IndependentControlStore;
use Flex\System\Filament\SystemPanelContribution;
use Flex\System\Internal\StoredInstallationMarkerReader;
use Flex\System\Release\Console\DoctorCommand;
use Flex\System\Release\TrustRootsDoctorCheck;
use Flex\System\Release\WriteBarrier;
use Flex\System\Release\WriteBarrierMiddleware;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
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
        $this->app->singleton(IndependentControlStore::class, static function (Application $app): IndependentControlStore {
            $path = $app->make(ConfigRepository::class)->get('flexcms.topology_path');

            return new IndependentControlStore(is_string($path) && $path !== '' ? $path : null);
        });
        $this->app->singleton(ControlStoreIsolation::class, static fn (Application $app): ControlStoreIsolation => $app->make(IndependentControlStore::class));
        $this->app->singleton(WriteBarrier::class);
        $this->app->singleton(TrustRootsDoctorCheck::class, static function (Application $app): TrustRootsDoctorCheck {
            return new TrustRootsDoctorCheck(
                pathResolver: static function () use ($app): ?string {
                    $config = $app->make(ConfigRepository::class);
                    $explicit = $config->get('flexcms.trust_roots_path');
                    if (is_string($explicit) && $explicit !== '') {
                        return $explicit;
                    }
                    $topology = $config->get('flexcms.topology_path');
                    if (is_string($topology) && $topology !== '') {
                        return dirname($topology).'/trust-roots.json';
                    }
                    $barrier = $config->get('flexcms.release.write_barrier_file');
                    if (is_string($barrier) && $barrier !== '') {
                        return dirname($barrier).'/trust-roots.json';
                    }

                    return null;
                },
            );
        });
        $this->app->tag([TrustRootsDoctorCheck::class], DoctorCheck::class);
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
            Container::getInstance()->make(WriteBarrier::class)->assertWritable();
        });
        $dispatcher->listen(CommandStarting::class, static function (CommandStarting $event): void {
            $command = $event->command ?? '';
            if (in_array($command, ['flex:approvals:expire', 'flex:extensions:run', 'flex:events:work', 'queue:work', 'queue:listen', 'schedule:run', 'schedule:work'], true)) {
                Container::getInstance()->make(WriteBarrier::class)->assertWritable();
            }
        });
        $dispatcher->listen(TransactionBeginning::class, static function (): void {
            $container = Container::getInstance();
            if (! $container->resolved(WriteBarrier::class)) {
                return;
            }
            $barrier = $container->make(WriteBarrier::class);
            if ($barrier->inFlightHttpWrites() > 0) {
                $barrier->assertWritable();
            }
        });

        if ($this->app->runningInConsole()) {
            $dispatcher->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([DoctorCommand::class]);
            });
        }
    }
}
