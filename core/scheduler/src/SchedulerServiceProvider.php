<?php

declare(strict_types=1);

namespace Flex\Scheduler;

use Flex\Scheduler\Internal\Commands\SweepWakeups;
use Flex\Scheduler\Internal\SchedulerOptions;
use Flex\Scheduler\Laravel\WakeupBindingsRegistrar;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SchedulerServiceProvider extends ServiceProvider
{
    /** @var list<class-string<PackageRegistrar>> */
    private const array REGISTRARS = [WakeupBindingsRegistrar::class];

    #[Override]
    public function register(): void
    {
        $this->app->tag((new SchedulerModule)->schemaSetProviders(), SchemaSetProvider::class);

        $this->mergeConfigFrom(__DIR__.'/../config/flex-scheduler.php', 'flex-scheduler');

        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->register($this->app);
        }

        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static fn (ArtisanStarting $event) => $event->artisan->resolveCommands([SweepWakeups::class]));
        }
    }

    public function boot(): void
    {
        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->boot($this->app);
        }

        if ($this->app->runningInConsole()) {
            $app = $this->app;
            $this->app->afterResolving(Schedule::class, static function (Schedule $schedule) use ($app): void {
                $cron = $app->make(SchedulerOptions::class)->sweepCron;
                if ($cron !== null) {
                    $schedule->command('flex:scheduler:sweep')->cron($cron)->withoutOverlapping();
                }
            });
        }
    }
}
