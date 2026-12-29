<?php

declare(strict_types=1);

namespace AzGuard\Laravel\Registrars;

use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Laravel\Gate\GateBridge;
use AzGuard\Laravel\Internal\About\AboutSection;
use AzGuard\Laravel\Internal\Console\Commands\CatalogCacheCommand;
use AzGuard\Laravel\Internal\Console\Commands\CatalogClearCommand;
use AzGuard\Laravel\Internal\Console\Commands\CatalogListCommand;
use AzGuard\Laravel\Internal\Console\Commands\DoctorCommand;
use AzGuard\Laravel\Internal\Console\Commands\ExplainCommand;
use AzGuard\Laravel\Internal\Console\Commands\GrantsListCommand;
use AzGuard\Laravel\Internal\Console\Commands\GrantsPruneCommand;
use AzGuard\Laravel\Internal\Console\Commands\PanelsListCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsCreateCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsDeleteCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsGrantCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsRevokeCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsShowCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesGrantCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesListCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesRenameKeyCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesRevokeCommand;
use AzGuard\Laravel\Internal\Console\Commands\SourcesListCommand;
use AzGuard\Laravel\Internal\Console\Commands\StateResetCommand;
use AzGuard\Laravel\Internal\Console\Commands\StorageMigrationCommand;
use AzGuard\Laravel\Internal\Http\Middleware\CheckPermission;
use AzGuard\Laravel\Internal\Http\Middleware\EnterPanel;
use AzGuard\Laravel\Internal\Queue\PanelContext;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelProvider;
use Illuminate\Auth\Access\Response;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;
use ReflectionMethod;

#[Internal('Laravel Gate, middleware, scheduler, queue, about, and configured panel provider registrar.')]
final class AzGuardLaravelRegistrar implements PackageRegistrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        $config = $app->make(AzGuardConfig::class);
        $this->registerConfiguredPanels($app, $config);

        $router = $app->make(Router::class);
        $router->aliasMiddleware(EnterPanel::ALIAS, EnterPanel::class);
        $router->aliasMiddleware(CheckPermission::ALIAS, CheckPermission::class);

        $events = $app->make('events');
        $events->listen(RouteMatched::class, [EnterPanel::class, 'outside']);

        if ($config->gateEnabled()) {
            $app->make(Gate::class)->before(
                static fn (?object $user, string $ability, array $arguments): ?Response => PanelRegistry::activeContainer($app)->make(GateBridge::class)($user, $ability, $arguments),
            );
        }

        if (class_exists(AboutCommand::class)) {
            AboutCommand::add(AboutSection::TITLE, AboutSection::class);
        }

        $events->listen(JobProcessing::class, [PanelContext::class, 'entering']);
        $events->listen([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class], [PanelContext::class, 'leaving']);

        $this->scheduleMaintenance($app, $config);
        $this->registerConsoleCommands($app);
    }

    private function registerConsoleCommands(Application $app): void
    {
        if (! $app->runningInConsole()) {
            return;
        }

        $app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
            $event->artisan->resolveCommands([
                CatalogCacheCommand::class, CatalogClearCommand::class, StorageMigrationCommand::class, ExplainCommand::class,
                DoctorCommand::class, PanelsListCommand::class, SourcesListCommand::class, CatalogListCommand::class,
                RolesListCommand::class, GrantsListCommand::class, PermissionsShowCommand::class, RolesGrantCommand::class,
                RolesRevokeCommand::class, PermissionsGrantCommand::class, PermissionsRevokeCommand::class,
                PermissionsCreateCommand::class, PermissionsDeleteCommand::class, RolesRenameKeyCommand::class,
                GrantsPruneCommand::class, StateResetCommand::class,
            ]);
        });
    }

    /**
     * Providers of modules register themselves; the ones listed in the configuration are registered here.
     *
     * @throws InvalidConfigurationException
     */
    private function registerConfiguredPanels(Application $app, AzGuardConfig $config): void
    {
        foreach ($config->panelProviders() as $provider) {
            if (! is_subclass_of($provider, PanelProvider::class)) {
                throw new InvalidConfigurationException(
                    'azguard.panels.providers lists '.$provider.', which is not a panel provider: it must extend '.PanelProvider::class.'.',
                );
            }

            $app->register($provider);
        }
    }

    private function scheduleMaintenance(Application $app, AzGuardConfig $config): void
    {
        $frequency = $config->pruneExpiredFrequency();

        if (! $config->scheduleEnabled() || $frequency === null) {
            return;
        }

        $configure = static function (Schedule $schedule) use ($frequency): void {
            $event = $schedule->command(GrantsPruneCommand::class);
            str_contains($frequency, ' ') ? $event->cron($frequency) : new ReflectionMethod(Event::class, $frequency)->invoke($event);
        };

        if ($app->resolved(Schedule::class)) {
            $configure($app->make(Schedule::class));

            return;
        }

        $app->afterResolving(Schedule::class, static function (mixed $resolved) use ($configure): void {
            if ($resolved instanceof Schedule) {
                $configure($resolved);
            }
        });
    }
}
